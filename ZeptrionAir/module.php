<?php
declare(strict_types=1);
class ZeptrionAir extends IPSModuleStrict
{
    private const TX = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';
    private const CS = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';
    private const DEVICE_MODULE_ID = '{75F3D2A4-9D4E-4E5C-A07E-8EFA49D824C1}';
    private const CHANNEL_TYPES = ['unused', 'light', 'dimmer', 'shutter', 'awning'];
    public function Create(): void
    {
        parent::Create();
        $this->SetBuffer('MotionInitialized', '0');
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('DeviceName', '');
        $this->RegisterPropertyString('DeviceType', '');
        $this->RegisterPropertyString('SerialNumber', '');
        $this->RegisterPropertyInteger('Channels', 2);
        // Sichtbarkeit aller erzeugten Variablen ist pro Geräteinstanz konfigurierbar.
        $this->RegisterPropertyBoolean('ShowOnline', true);
        $this->RegisterPropertyBoolean('ShowIPAddress', false);
        $this->RegisterPropertyBoolean('ShowDeviceTypeInfo', false);
        $this->RegisterPropertyBoolean('ShowSerialNumberInfo', false);
        $this->RegisterPropertyBoolean('ShowSoftwareInfo', false);
        $this->RegisterPropertyBoolean('ShowRSSI', true);
        $this->RegisterPropertyBoolean('ShowChannelActualValues', false);
        $this->RegisterPropertyBoolean('ShowScenes', false); // Migration: wird nicht mehr für neue Szenenauswahl verwendet.
        $this->RegisterTimer('PollTimer', 0, 'ZEPA_Poll($_IPS[\'TARGET\']);');
        $this->RegisterTimer('InfoTimer', 0, 'ZEPA_RefreshRuntimeInfo($_IPS[\'TARGET\']);');
        $this->RegisterTimer('NotifyTimer', 0, 'ZEPA_NotifyTick($_IPS[\'TARGET\']);'); // Migration, bleibt aus
        $this->RegisterPropertyInteger('RecoveryInterval', 10);
        $this->RegisterTimer('RecoveryTimer', 0, 'ZEPA_RecoveryTick($_IPS[\'TARGET\']);');
        $this->RegisterTimer('LearnKickTimer', 0, 'ZEPA_LearnKickTick($_IPS[\'TARGET\']);');
        $this->RegisterTimer('OwnMotorTimer', 0, 'ZEPA_OwnMotorTick($_IPS[\'TARGET\']);');
        $this->RegisterTimer('SceneResetTimer', 0, ''); // Migration: Szenenwert bleibt nun stehen.
        $this->RegisterTimer('SceneReferenceTimer', 0, 'ZEPA_SceneReferenceTick($_IPS[\'TARGET\']);');
        $this->RegisterAttributeInteger('CommunicationFailures', 0);
        $this->RegisterAttributeBoolean('LastRequestSkipped', false);
        $this->RegisterAttributeString('MotorRuntimeState', '{}');
        $this->RegisterAttributeString('OwnMotorState', '{}');
        $this->RegisterAttributeString('MotorLearnedTimes', '{}');
        $this->RegisterAttributeString('SmartButtonScenes', '[]');
        $this->RegisterAttributeString('SmartButtonToken', '');
        $this->RegisterAttributeString('SmartButtonAdminToken', '');
        $this->RegisterAttributeString('SceneReferences', '{}');
        $this->RegisterAttributeString('PendingSceneReferences', '[]');
        $this->SetBuffer('NotifyBuffer', '');
        $this->SetBuffer('NotifyListening', '0');
        $this->SetBuffer('NotifyPending', '');
        $this->SetBuffer('NotifyOnline', '0');
        $this->SetBuffer('NotifyConnectionStatus', '104');
        $this->SetBuffer('NotifyDeadline', '0');
        for ($channel = 1; $channel <= 4; $channel++) {
            $this->RegisterPropertyString('Channel' . $channel . 'Type', 'unused');
            $this->RegisterPropertyString('Channel' . $channel . 'Name', 'Kanal ' . $channel);
            $this->RegisterPropertyBoolean('Channel' . $channel . 'Scenes', false);
            $this->RegisterPropertyInteger('Channel' . $channel . 'UpTimeMs', 27000);
            $this->RegisterPropertyInteger('Channel' . $channel . 'DownTimeMs', 27000);
            $this->RegisterPropertyInteger('Channel' . $channel . 'StepPercent', 10);
            $this->RegisterPropertyInteger('Channel' . $channel . 'LamellaTimeMs', 1000);
            for ($scene = 1; $scene <= 4; $scene++) {
                $this->RegisterPropertyString('Channel' . $channel . 'Scene' . $scene . 'Name', 'Szene ' . $scene);
                $this->RegisterPropertyBoolean('Channel' . $channel . 'Scene' . $scene . 'Visible', false);
            }
        }
    }
    public function GetCompatibleParents(): string
    {
        return json_encode(['type' => 'require', 'moduleIDs' => [self::CS]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function GetConfigurationForParent(): string
    {
        $host = trim($this->ReadPropertyString('Host'));
        return json_encode([
            'Host' => $host,
            'Port' => 80,
            'Open' => true
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function GetConfigurationForm(): string
    {
        $elements = [];
        $host = trim($this->ReadPropertyString('Host'));
        $hostItems = [
            [
                'type' => 'ValidationTextBox',
                'name' => 'Host',
                'caption' => 'IP-Adresse / Hostname'
            ]
        ];
        if ($host !== '') {
            $ip = gethostbyname($host);
            if ($ip === $host && filter_var($host, FILTER_VALIDATE_IP) === false) {
                $ip = '';
            }
            $caption = 'Gerät öffnen: http://' . $host . '/';
            if ($ip !== '' && $ip !== $host) {
                $caption .= '  (IP: ' . $ip . ')';
            }
            $hostItems[] = [
                'type' => 'Label',
                'caption' => $caption,
                'link' => true
            ];
        }
        $elements[] = ['type' => 'RowLayout', 'items' => $hostItems];
        $maxChannels = max(1, min(4, $this->ReadPropertyInteger('Channels')));
        $smartButtonAssignments = json_decode($this->GetSmartButtonAssignments($this->InstanceID), true);
        if (!is_array($smartButtonAssignments)) { $smartButtonAssignments = []; }
        // Ein Smartfront kann bis zu vier Smart-Taster/Belegungen besitzen.
        // Alle gespeicherten Belegungen der Instanz am Smart-Taster-Kanal anzeigen;
        // nicht eine Belegung pro unbenutztem Kanal verteilen.
        $smartButtonAssignments = array_slice($smartButtonAssignments, 0, 4);
        for ($channel = 1; $channel <= $maxChannels; $channel++) {
            $typeLabel = match (strtolower($this->ReadPropertyString('Channel' . $channel . 'Type'))) {
                'light' => 'Licht',
                'dimmer' => 'Dimmer',
                'shutter' => 'Rollo',
                'awning' => 'Markise',
                default => 'Nicht verwendet'
            };
            if ($typeLabel === 'Nicht verwendet' && $smartButtonAssignments !== []) {
                $items = [
                    [
                        'type' => 'Label',
                        'caption' => 'Art: Smart-Taster'
                    ]
                ];
                foreach ($smartButtonAssignments as $assignment) {
                    $items[] = [
                        'type' => 'Label',
                        'caption' => 'Szene: ' . (string)($assignment['name'] ?? 'Smart-Taster')
                    ];
                    $targets = is_array($assignment['targets'] ?? null) ? $assignment['targets'] : [];
                    foreach ($targets as $target) {
                        $items[] = [
                            'type' => 'Label',
                            'caption' => '→ ' . (string)$target
                        ];
                    }
                }
                $items[] = [
                    'type' => 'Button',
                    'caption' => 'Smart-Taster konfigurieren',
                    'link' => true,
                    'onClick' => "echo " . var_export($this->SmartButtonAdminURL(), true) . ";"
                ];
            } else {
                $items = [
                    [
                        'type' => 'ValidationTextBox',
                        'name' => 'Channel' . $channel . 'Name',
                        'caption' => 'Name'
                    ],
                    [
                        'type' => 'Label',
                        'caption' => 'Art: ' . $typeLabel
                    ]
                ];
                if ($typeLabel === 'Nicht verwendet') {
                    $items[] = [
                        'type' => 'Button',
                        'caption' => 'Smart-Taster konfigurieren',
                        'link' => true,
                        'onClick' => "echo " . var_export($this->SmartButtonAdminURL(), true) . ";"
                    ];
                }
            }
            $sceneItems = [];
            if ($typeLabel !== 'Nicht verwendet') {
                for ($scene = 1; $scene <= 4; $scene++) {
                    $sceneName = trim($this->ReadPropertyString('Channel' . $channel . 'Scene' . $scene . 'Name'));
                    $sceneCaption = 'S' . $scene;
                    if ($sceneName !== '' && strcasecmp($sceneName, 'Szene ' . $scene) !== 0) {
                        $sceneCaption .= ' - ' . $sceneName;
                    }

                    $sceneDetailItems = [
                        [
                            'type' => 'CheckBox',
                            'name' => 'Channel' . $channel . 'Scene' . $scene . 'Visible',
                            'caption' => 'In Bedienung anzeigen'
                        ],
                        [
                            'type' => 'ValidationTextBox',
                            'name' => 'Channel' . $channel . 'Scene' . $scene . 'Name',
                            'caption' => 'Name'
                        ]
                    ];

                    $referenceText = $this->FormatSceneReference($channel, $scene);
                    $sceneType = strtolower($this->ReadPropertyString('Channel' . $channel . 'Type'));
                    if (in_array($sceneType, ['dimmer', 'shutter', 'awning'], true)) {
                        $sceneDetailItems[] = [
                            'type' => 'Label',
                            'name' => 'Channel' . $channel . 'Scene' . $scene . 'Reference',
                            'caption' => $referenceText !== '' ? 'Gespeichert: ' . $referenceText : 'Gespeichert: –'
                        ];
                    }

                    $sceneDetailItems[] = [
                        'type' => 'RowLayout',
                        'items' => [
                            [
                                'type' => 'Button',
                                'caption' => 'Speichern',
                                'onClick' => 'ZEPA_StoreScene($id, ' . $channel . ', ' . $scene . ');'
                            ],
                            [
                                'type' => 'Button',
                                'caption' => 'Löschen',
                                'onClick' => 'ZEPA_DeleteScene($id, ' . $channel . ', ' . $scene . ');'
                            ]
                        ]
                    ];

                    $sceneItems[] = [
                        'type' => 'ExpansionPanel',
                        'caption' => $sceneCaption,
                        'expanded' => false,
                        'items' => $sceneDetailItems
                    ];
                }
                $items[] = [
                    'type' => 'ExpansionPanel',
                    'caption' => 'Szenen verwalten',
                    'expanded' => false,
                    'items' => $sceneItems
                ];
            }
            $type = strtolower($this->ReadPropertyString('Channel' . $channel . 'Type'));
            if ($type === 'dimmer') {
                $items[] = [
                    'type' => 'ExpansionPanel',
                    'name' => 'Channel' . $channel . 'DimmerConfig',
                    'caption' => 'Dimmer konfigurieren',
                    'expanded' => false,
                    'items' => [
                        ['type' => 'NumberSpinner', 'name' => 'Channel' . $channel . 'UpTimeMs', 'caption' => 'Zeit 0 → 100 % (ms)', 'minimum' => 100, 'maximum' => 32000],
                        ['type' => 'NumberSpinner', 'name' => 'Channel' . $channel . 'DownTimeMs', 'caption' => 'Zeit 100 → 0 % (ms)', 'minimum' => 100, 'maximum' => 32000],
                        ['type' => 'NumberSpinner', 'name' => 'Channel' . $channel . 'StepPercent', 'caption' => 'Schrittweite (%)', 'minimum' => 1, 'maximum' => 100]
                    ]
                ];
            } elseif ($type === 'shutter') {
                $items[] = [
                    'type' => 'ExpansionPanel',
                    'name' => 'Channel' . $channel . 'ShutterConfig',
                    'caption' => 'Rollo konfigurieren',
                    'expanded' => false,
                    'items' => [
                        ['type' => 'NumberSpinner', 'name' => 'Channel' . $channel . 'UpTimeMs', 'caption' => 'Fahrzeit ganz zu → ganz auf (ms)', 'minimum' => 100],
                        ['type' => 'NumberSpinner', 'name' => 'Channel' . $channel . 'DownTimeMs', 'caption' => 'Fahrzeit ganz auf → ganz zu (ms)', 'minimum' => 100],
                        ['type' => 'NumberSpinner', 'name' => 'Channel' . $channel . 'StepPercent', 'caption' => 'Schrittweite Position (%)', 'minimum' => 1, 'maximum' => 100],
                        ['type' => 'NumberSpinner', 'name' => 'Channel' . $channel . 'LamellaTimeMs', 'caption' => 'Lamellenzeit geschlossen → offen (ms)', 'minimum' => 100],
                        ['type' => 'Label', 'caption' => $this->MotorLearnedTimeCaption($channel)],
                        ['type' => 'Button', 'caption' => 'Fahrzeiten automatisch einlernen', 'onClick' => 'echo ZEPA_StartTravelLearning($id, ' . $channel . ');']
                    ]
                ];
            } elseif ($type === 'awning') {
                $items[] = [
                    'type' => 'ExpansionPanel',
                    'name' => 'Channel' . $channel . 'AwningConfig',
                    'caption' => 'Markise konfigurieren',
                    'expanded' => false,
                    'items' => [
                        ['type' => 'NumberSpinner', 'name' => 'Channel' . $channel . 'UpTimeMs', 'caption' => 'Fahrzeit ganz eingefahren → ganz ausgefahren (ms)', 'minimum' => 100],
                        ['type' => 'NumberSpinner', 'name' => 'Channel' . $channel . 'DownTimeMs', 'caption' => 'Fahrzeit ganz ausgefahren → ganz eingefahren (ms)', 'minimum' => 100],
                        ['type' => 'NumberSpinner', 'name' => 'Channel' . $channel . 'StepPercent', 'caption' => 'Schrittweite Position (%)', 'minimum' => 1, 'maximum' => 100],
                        ['type' => 'Label', 'caption' => $this->MotorLearnedTimeCaption($channel)],
                        ['type' => 'Button', 'caption' => 'Fahrzeiten automatisch einlernen', 'onClick' => 'echo ZEPA_StartTravelLearning($id, ' . $channel . ');']
                    ]
                ];
            }
            $channelName = trim($this->ReadPropertyString('Channel' . $channel . 'Name'));
            $channelCaption = 'Kanal ' . $channel;
            if ($channelName !== '' && strcasecmp($channelName, 'Kanal ' . $channel) !== 0) {
                $channelCaption .= ' - ' . $channelName;
            }
            $elements[] = [
                'type' => 'ExpansionPanel',
                'caption' => $channelCaption,
                'items' => $items
            ];
        }
        $elements[] = [
            'type' => 'ExpansionPanel',
            'caption' => 'Variablen',
            'expanded' => true,
            'items' => [
                ['type' => 'CheckBox', 'name' => 'ShowOnline', 'caption' => 'Erreichbar'],
                ['type' => 'CheckBox', 'name' => 'ShowIPAddress', 'caption' => 'IP-Adresse'],
                ['type' => 'CheckBox', 'name' => 'ShowDeviceTypeInfo', 'caption' => 'Gerätetyp'],
                ['type' => 'CheckBox', 'name' => 'ShowSerialNumberInfo', 'caption' => 'Seriennummer'],
                ['type' => 'CheckBox', 'name' => 'ShowSoftwareInfo', 'caption' => 'Software / Firmware'],
                ['type' => 'CheckBox', 'name' => 'ShowRSSI', 'caption' => 'WLAN RSSI'],
                ['type' => 'CheckBox', 'name' => 'ShowChannelActualValues', 'caption' => 'Kanal-Istwerte']
            ]
        ];
        $form = [
            'elements' => $elements,
            'actions' => [
                [
                    'type' => 'Button',
                    'caption' => 'zeptrionAIR neu starten',
                    'onClick' => 'echo ZEPA_RebootDevice($id);'
                ],
            ],
            'status' => [
                ['code' => 102, 'icon' => 'active', 'caption' => 'Aktiv'],
                ['code' => 104, 'icon' => 'inactive', 'caption' => 'Verbindung wird hergestellt'],
                ['code' => 201, 'icon' => 'inactive', 'caption' => 'IP-Adresse / Hostname fehlt'],
                ['code' => 202, 'icon' => 'error', 'caption' => 'Kommunikationsfehler']
            ]
        ];
        return json_encode($form, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        if ($this->GetBuffer('MotionInitialized') !== '1') {
            $this->RestoreMotionAfterStartup();
        }
        if ($this->ReadAttributeString('SmartButtonToken') === '') {
            $this->WriteAttributeString('SmartButtonToken', bin2hex(random_bytes(16)));
        }
        if ($this->ReadAttributeString('SmartButtonAdminToken') === '') {
            $this->WriteAttributeString('SmartButtonAdminToken', bin2hex(random_bytes(32)));
        }
        $this->UpdateSmartButtonHook();
        $this->SendDebug('Lifecycle', 'ApplyChanges gestartet', 0);
        // Alte Long-Poll/SSE-Experimente bleiben deaktiviert.
        $this->SetTimerInterval('SceneResetTimer', 0);
        $this->ApplyChannelVariables();
        $this->ApplyInfoVariables();
        if (trim($this->ReadPropertyString('Host')) === '') {
            $this->SetTimerInterval('PollTimer', 0);
            $this->SetTimerInterval('InfoTimer', 0);
            $this->SetTimerInterval('NotifyTimer', 0);
            $this->SetTimerInterval('RecoveryTimer', 0);
            $this->StartNotifyListener();
            $this->SetStatus(201);
            return;
        }
        // Kanalstatus wird für alle Kanaltypen einheitlich über chnotify geführt.
        // chscan erfolgt beim Start des Notify-Listeners sowie bei Recovery;
        // ein zyklisches 5-s-chscan-Polling ist nicht mehr erforderlich.
        $this->WriteAttributeInteger('CommunicationFailures', 0);
        $this->SendDebug('CHNOTIFY','Listener aktiviert',0);
        $this->SetTimerInterval('NotifyTimer', 0);
        $this->SetTimerInterval('PollTimer', 0);
        $this->SendDebug('Polling', 'chscan-Dauerpolling deaktiviert – Kanalstatus über chnotify', 0);
        $this->StartNotifyListener();
        $this->SetTimerInterval('InfoTimer', 60000);
        $this->CheckNotifySocket();
        $this->RefreshDeviceInfo();
    }
    private function RestoreMotionAfterStartup(): void
    {
        $this->SetTimerInterval('LearnKickTimer', 0);
        $this->SetTimerInterval('SceneReferenceTimer', 0);
        $this->WriteAttributeString('PendingSceneReferences', '[]');
        $this->WriteMotorState([]);
        $now = (int)round(microtime(true) * 1000);
        $remaining = [];
        $retry = false;
        foreach ($this->ReadOwnMotorStates() as $channel => $job) {
            if (!isset($job['stopCommand'])) continue;
            $configured = trim($this->ReadPropertyString('Host')) !== ''
                && $channel >= 1 && $channel <= $this->ReadPropertyInteger('Channels')
                && in_array($this->ReadPropertyString('Channel' . $channel . 'Type'), ['shutter', 'awning'], true);
            if (!$configured) continue;
            // Never replay a direction change, queued movement or long-expired stop.
            if (($job['stopFailed'] ?? false) || ($job['until'] ?? 0) < $now - 5000) {
                $remaining[$channel] = ['stopFailed' => true, 'stopCommand' => 'stop'];
                $this->LogMessage('Kanal ' . $channel . ': Motorposition nach Neustart unbestätigt. Stopp prüfen.', KL_ERROR);
                continue;
            }
            $remaining[$channel] = ['type' => 'position', 'until' => 0, 'stopCommand' => 'stop'];
            $retry = true;
        }
        $this->WriteOwnMotorStates($remaining);
        $this->SetTimerInterval('OwnMotorTimer', $retry ? 100 : 0);
        $this->SetBuffer('MotionInitialized', '1');
    }

    private function SetCommunicationReady(): void
    {
        $status = 102;
        if ($this->GetBuffer('NotifyListening') === '1') {
            $status = (int)$this->GetBuffer('NotifyConnectionStatus');
            if (!in_array($status, [102, 104, 202], true)) $status = 104;
        }
        $this->SetCommunicationStatus($status);
    }

    private function SetCommunicationStatus(int $status): void
    {
        foreach ($this->ReadOwnMotorStates() as $state) {
            if ((bool)($state['stopFailed'] ?? false)) {
                $this->SetStatus(202);
                return;
            }
        }
        $this->SetStatus($status);
    }

    private function HasHealthyNotifyConnection(): bool
    {
        return $this->GetBuffer('NotifyListening') === '1'
            && $this->GetBuffer('NotifyOnline') === '1'
            && $this->HasActiveParent()
            && microtime(true) < (float)$this->GetBuffer('NotifyDeadline');
    }

    private function ConfirmNotifyCommunication(): void
    {
        $this->SetBuffer('NotifyOnline', '1');
        $this->SetBuffer('NotifyConnectionStatus', '102');
        if ($this->ReadAttributeInteger('CommunicationFailures') > 0) {
            $this->SendDebug('Kommunikation', 'Client Socket antwortet wieder – Kommunikationsfehler zurückgesetzt', 0);
            $this->LogMessage('Kommunikation über Client Socket wiederhergestellt', KL_MESSAGE);
        }
        $this->WriteAttributeInteger('CommunicationFailures', 0);
        if ($this->ReadPropertyBoolean('ShowOnline')) {
            $this->SetValueIfChanged('Online', true);
        }
        $this->SetCommunicationReady();
    }

    private function IsMotorOnlyDevice(): bool
    {
        $found = false;
        for ($channel = 1; $channel <= 4; $channel++) {
            $type = strtolower(trim($this->ReadPropertyString('Channel' . $channel . 'Type')));
            if ($type === '' || $type === 'unused') {
                continue;
            }
            $found = true;
            if (!in_array($type, ['shutter', 'awning'], true)) {
                return false;
            }
        }
        return $found;
    }
    public function Poll(): void
    {
        $this->SetTimerInterval('PollTimer', 0);
        $host = trim($this->ReadPropertyString('Host'));
        if ($host === '') {
            return;
        }
        // Reine Motoraktoren liefern über chscan keine verwertbare Position.
        if ($this->IsMotorOnlyDevice()) {
            $this->SetTimerInterval('PollTimer', 0);
            return;
        }
        $data = $this->HttpXmlGet('/zrap/chscan');
        if ($this->ReadAttributeBoolean('LastRequestSkipped')) {
            $this->SendDebug('Poll', 'Übersprungen – Gerätekommunikation läuft bereits', 0);
            return;
        }
        if ($data === null) {
            $failures = $this->ReadAttributeInteger('CommunicationFailures') + 1;
            $this->WriteAttributeInteger('CommunicationFailures', $failures);
            if ($failures >= 3) {
                if ($this->ReadPropertyBoolean('ShowOnline')) {
                    $this->SetValueIfChanged('Online', false);
                }
                // Beim dritten Fehler wechselt die Instanz auf Status 202.
                // Nur beim eigentlichen Statuswechsel eine deutliche Meldung ausgeben,
                // damit der Debug bei weiteren 60-s-Fehlern nicht unnötig vollgeschrieben wird.
                if ($failures === 3) {
                    $message = 'Gerät nicht erreichbar – Kommunikation nach 3 aufeinanderfolgenden Poll-Fehlern abgebrochen';
                    $this->SendDebug('Instanzstatus', $message, 0);
                    $this->LogMessage('Kommunikation zum Gerät abgebrochen', KL_ERROR);
                }
                $this->SetStatus(202);
            }
            return;
        }
        $failures = $this->ReadAttributeInteger('CommunicationFailures');
        if ($failures > 0) {
            $this->WriteAttributeInteger('CommunicationFailures', 0);

            $message = 'Gerät wieder erreichbar – Kommunikation wiederhergestellt, Pollintervall zurück auf 5 s';
            $this->SendDebug('Poll', $message, 0);
            $this->LogMessage('Kommunikation wiederhergestellt', KL_MESSAGE);
        }
        $this->SendDebug(
            'Poll',
            'Einmalige Statusabfrage | ' .
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            0
        );
        $this->ApplyChannelStates($data, 'chscan');
        if ($this->ReadPropertyBoolean('ShowOnline') && $this->GetBuffer('NotifyOnline') === '1') {
            $this->SetValueIfChanged('Online', true);
        }
        $this->SetCommunicationReady();
    }
    public function RebootDevice(): string
    {
        $host = trim($this->ReadPropertyString('Host'));
        if ($host === '') {
            return 'Neustart nicht möglich: Kein Host konfiguriert.';
        }
        // Laut zrap-API startet cmd=reboot nur das WLAN-Gerät neu und behält
        // dessen Konfiguration. Factory-/Network-Reset werden hier bewusst
        // NICHT angeboten.
        $url = 'http://' . $host . '/zrap/sys';
        $curl = curl_init();
        if ($curl === false) {
            return 'Neustart nicht möglich: cURL konnte nicht initialisiert werden.';
        }
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 1000,
            CURLOPT_TIMEOUT_MS => 3000,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => http_build_query(['cmd' => 'reboot']),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded']
        ]);
        $response = curl_exec($curl);
        $error = curl_error($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($response === false || $error !== '' || $httpCode < 200 || $httpCode >= 400) {
            $this->SendDebug('Geräte-Neustart', 'Nicht gesendet / HTTP ' . $httpCode . ($error !== '' ? ' / ' . $error : ''), 0);
            return 'Neustart konnte nicht ausgelöst werden. Das Gerät antwortet nicht auf die API.';
        }
        $this->SendDebug('Geräte-Neustart', 'Befehl akzeptiert / HTTP ' . $httpCode, 0);
        // Ein erfolgreicher POST bestätigt zunächst nur die Annahme des Befehls.
        // Für eine echte Erfolgsmeldung warten wir, bis /zrap/id nach dem Neustart
        // wieder erreichbar ist.
        usleep(1500000);
        for ($attempt = 1; $attempt <= 12; $attempt++) {
            $id = $this->HttpXmlGet('/zrap/id');
            if ($id !== null) {
                $this->SetCommunicationReady();
                $this->Poll();
                $this->RefreshDeviceInfo();
                $this->SendDebug('Geräte-Neustart', 'Gerät wieder erreichbar', 0);
                return 'Neustart erfolgreich: Das zeptrionAIR-Gerät ist wieder erreichbar.';
            }
            usleep(1000000);
        }
        return 'Neustart wurde ausgelöst, aber das Gerät war nach ca. 14 Sekunden noch nicht wieder erreichbar.';
    }
    public function RefreshRuntimeInfo(): void
    {
        $this->CheckNotifySocket();
        if ($this->IsMotorOnlyDevice()) {
            $this->RefreshMotorCommunication();
            return;
        }
        $failures = $this->ReadAttributeInteger('CommunicationFailures');
        if ($failures > 0) {
            $this->SendDebug('Info', 'Übersprungen – Status-Poll befindet sich in Fehler-/Erholungsphase (' . $failures . ')', 0);
            return;
        }
        $this->SendDebug('Info', '60-s-Infoabfrage: RSSI', 0);
        $this->RefreshRSSI();
    }
    private function RefreshMotorCommunication(): void
    {
        $this->SendDebug('Info', '60-s-Kommunikationstest Motoraktor: RSSI', 0);
        $rssi = $this->HttpXmlGet('/zrap/rssi');
        if ($this->ReadAttributeBoolean('LastRequestSkipped')) {
            $this->SendDebug('Info', 'RSSI-Test übersprungen – Gerätekommunikation läuft bereits', 0);
            return;
        }
        if ($rssi === null) {
            // A separate HTTP/DNS failure must not override a responding socket.
            // The notify watchdog detects a stalled connection independently.
            if ($this->HasHealthyNotifyConnection() || $this->GetBuffer('NotifyConnectionStatus') === '104') {
                $this->SendDebug('RSSI', 'Keine Antwort – Client Socket antwortet weiterhin; kein Geräteausfall', 0);
                return;
            }
            $failures = $this->ReadAttributeInteger('CommunicationFailures') + 1;
            $this->WriteAttributeInteger('CommunicationFailures', $failures);
            // Motoraktoren werden bewusst nur einmal pro Minute geprüft.
            // Auch bei einem Fehler wird die Abfrage nicht beschleunigt.
            $this->SetTimerInterval('InfoTimer', 60000);
            $this->SendDebug(
                'Kommunikation Fehler',
                'Keine Antwort (' . $failures . ') – nächster Kommunikationstest in 60 s',
                0
            );
            if ($failures >= 3) {
                if ($this->ReadPropertyBoolean('ShowOnline')) {
                    $this->SetValueIfChanged('Online', false);
                }
                if ($failures === 3) {
                    $this->SendDebug('Instanzstatus', 'Gerät nicht erreichbar – 3 aufeinanderfolgende Kommunikationsfehler', 0);
                    $this->LogMessage('Kommunikation zum Gerät abgebrochen', KL_ERROR);
                }
                $this->SetStatus(202);
            }
            return;
        }
        $failures = $this->ReadAttributeInteger('CommunicationFailures');
        if ($failures > 0) {
            $this->WriteAttributeInteger('CommunicationFailures', 0);
            $this->SetTimerInterval('InfoTimer', 60000);
            $this->SendDebug('Kommunikation', 'Gerät wieder erreichbar – Kommunikationstest zurück auf 60 s', 0);
            $this->LogMessage('Kommunikation wiederhergestellt', KL_MESSAGE);
        } else {
            $this->SetTimerInterval('InfoTimer', 60000);
        }
        $value = $this->FindNumericValue($rssi, ['rssi', 'val', 'value']);
        if ($value !== null) {
            $rounded = (int)round($value);
            $this->SendDebug('RSSI', 'Erfolgreich: ' . $rounded . ' dBm', 0);
            if ($this->ReadPropertyBoolean('ShowRSSI')) {
                $this->SetValueIfChanged('RSSI', $rounded);
            }
        }
        if ($this->ReadPropertyBoolean('ShowOnline') && $this->GetBuffer('NotifyOnline') === '1') {
            $this->SetValueIfChanged('Online', true);
        }
        $this->SetCommunicationReady();
    }
    public function RefreshDeviceInfo(): void
    {
        $host = trim($this->ReadPropertyString('Host'));
        if ($host === '') {
            return;
        }
        $ip = gethostbyname($host);
        if ($ip === $host && filter_var($host, FILTER_VALIDATE_IP) === false) {
            $ip = '';
        }
        // /zrap/id nur beim Start bzw. ApplyChanges lesen. Diese Daten ändern
        // sich im laufenden Betrieb nicht.
        $id = $this->HttpXmlGet('/zrap/id');
        if (!$this->ReadAttributeBoolean('LastRequestSkipped') && $id !== null) {
            if ($this->ReadPropertyBoolean('ShowDeviceTypeInfo')) {
                $this->SetValueIfChanged('DeviceTypeInfo', (string)($id['type'] ?? $this->ReadPropertyString('DeviceType')));
            }
            if ($this->ReadPropertyBoolean('ShowSerialNumberInfo')) {
                $this->SetValueIfChanged('SerialNumberInfo', (string)($id['sn'] ?? $this->ReadPropertyString('SerialNumber')));
            }
            if ($this->ReadPropertyBoolean('ShowSoftwareInfo')) {
                $this->SetValueIfChanged('SoftwareInfo', (string)($id['sw'] ?? ''));
            }
        }
        if ($this->ReadPropertyBoolean('ShowIPAddress')) {
            $this->SetValueIfChanged('IPAddress', $ip);
        }
        $this->RefreshRSSI();
    }
    private function RefreshRSSI(): void
    {
        $rssi = $this->HttpXmlGet('/zrap/rssi');
        if ($this->ReadAttributeBoolean('LastRequestSkipped')) {
            $this->SendDebug('RSSI', 'Übersprungen – Gerätekommunikation läuft bereits', 0);
            return;
        }
        // Ein RSSI-Fehler zählt bewusst nicht als Geräteausfall.
        if ($rssi === null) {
            $this->SendDebug('RSSI', 'Keine Antwort – wird beim nächsten Info-Slot erneut versucht', 0);
            return;
        }
        $value = $this->FindNumericValue($rssi, ['rssi', 'val', 'value']);
        if ($value !== null) {
            $rounded = (int)round($value);
            $this->SendDebug('RSSI', 'Erfolgreich: ' . $rounded . ' dBm', 0);
            if ($this->ReadPropertyBoolean('ShowRSSI')) {
                $this->SetValueIfChanged('RSSI', $rounded);
            }
        } else {
            $this->SendDebug('RSSI', 'Antwort erhalten, aber kein RSSI-Wert gefunden', 0);
        }
        if ($this->ReadPropertyBoolean('ShowOnline') && $this->GetBuffer('NotifyOnline') === '1') {
            $this->SetValueIfChanged('Online', true);
        }
    }
    public function RequestAction(string $Ident, mixed $Value): void
    {
        $lock = 'ZEPA_Motion_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 3000)) {
            throw new RuntimeException('Gerätebedienung belegt');
        }
        try {
            $this->RequestActionLocked($Ident, $Value);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function RequestActionLocked(string $Ident, mixed $Value): void
    {
        if (!preg_match('/^Ch([1-4])(Switch|DimmerSwitch|Level|Position|Lamella|Command|Scene)$/', (string)$Ident, $m)) {
            throw new Exception('Ungültiger Ident: ' . $Ident);
        }
        $channel = (int)$m[1];
        $action = $m[2];
        $this->ValidateChannel($channel);
        switch ($action) {
            case 'DimmerSwitch':
                $switchIdent = 'Ch' . $channel . 'DimmerSwitch';
                $levelIdent = 'Ch' . $channel . 'Level';
                if (!(bool)$Value) {
                    // Ausschalten verändert die zuletzt gewählte Dimmstufe nicht.
                    if ($this->SendUserCommand($channel, 'off')) {
                        $this->SetValueIfChanged($switchIdent, false);
                    }
                    return;
                }
                // Beim Einschalten bewusst von AUS/0 hochdimmen, damit die Lampe
                // nicht kurz mit voller Helligkeit aufblitzt. Die Helligkeits-
                // variable enthält weiterhin die zuletzt gewählte Dimmstufe.
                $levelID = $this->FindManagedVariableID($levelIdent);
                $target = $levelID > 0 ? (int)GetValue($levelID) : 0;
                if ($target <= 0) {
                    // Für eine noch nie gesetzte Dimmstufe einen kleinen,
                    // sicheren Startwert verwenden.
                    $target = max(1, min(100, $this->ReadPropertyInteger('Channel' . $channel . 'StepPercent')));
                }
                $time = (int)round($target * $this->ReadPropertyInteger('Channel' . $channel . 'UpTimeMs') / 100);
                $time = max(100, min(32000, $time));
                if ($this->SendUserCommand($channel, 'dim_up_' . $time)) {
                    $this->SetValueIfChanged($levelIdent, $target);
                    $this->SetValueIfChanged($switchIdent, true);
                }
                return;
            case 'Level':
                // Lichtkachel: 0 % bedeutet AUS, 1..100 % bedeutet EIN mit
                // entsprechender Intensität. Der Slider darf deshalb bis 0 gehen.
                $target = max(0, min(100, (int)$Value));
                $step = max(1, min(100, $this->ReadPropertyInteger('Channel' . $channel . 'StepPercent')));
                if ($target > 0) {
                    $target = max($step, min(100, (int)round($target / $step) * $step));
                }
                $ident = 'Ch' . $channel . 'Level';
                $switchIdent = 'Ch' . $channel . 'DimmerSwitch';
                // Die Dimmer-Variablen liegen für die kombinierte Lichtdarstellung
                // unter einem Dummy. Deshalb nicht GetIDForIdent() direkt auf der
                // Modulinstanz verwenden.
                $id = $this->FindManagedVariableID($ident);
                $current = $id > 0 ? (int)GetValue($id) : 0;
                $switchID = $this->FindManagedVariableID($switchIdent);
                $isOn = $switchID > 0 ? (bool)GetValue($switchID) : false;
                // 0 % ist ein echter AUS-Befehl und wird auch als Status 0/false
                // zurückgemeldet.
                if ($target === 0) {
                    if ($this->SendUserCommand($channel, 'off')) {
                        $this->SetValueIfChanged($ident, 0);
                        $this->SetValueIfChanged($switchIdent, false);
                    }
                    return;
                }
                // Wird die Intensität bei ausgeschaltetem Licht auf >0 gesetzt,
                // fährt der Dimmer aus AUS/0 direkt auf den gewünschten Wert.
                if (!$isOn) {
                    $time = (int)round($target * $this->ReadPropertyInteger('Channel' . $channel . 'UpTimeMs') / 100);
                    $time = max(100, min(32000, $time));
                    if ($this->SendUserCommand($channel, 'dim_up_' . $time)) {
                        $this->SetValueIfChanged($ident, $target);
                        $this->SetValueIfChanged($switchIdent, true);
                    }
                    return;
                }
                if ($target === $current) {
                    return;
                }
                $time = $target > $current
                    ? (int)round(($target - $current) * $this->ReadPropertyInteger('Channel' . $channel . 'UpTimeMs') / 100)
                    : (int)round(($current - $target) * $this->ReadPropertyInteger('Channel' . $channel . 'DownTimeMs') / 100);
                $time = max(100, min(32000, $time));
                $command = $target > $current ? 'dim_up_' . $time : 'dim_down_' . $time;
                if ($this->SendUserCommand($channel, $command)) {
                    $this->SetValueIfChanged($ident, $target);
                    $this->SetValueIfChanged($switchIdent, true);
                }
                return;
            case 'Position':
                $target=max(0,min(100,(int)$Value));
                $step=max(1,min(100,$this->ReadPropertyInteger('Channel'.$channel.'StepPercent')));
                $target=max(0,min(100,(int)round($target/$step)*$step));
                $ident='Ch'.$channel.'Position';
                $nowMs=(int)round(microtime(true)*1000);
                $own=$this->GetOwnMotorState($channel);
                if (($own['type']??'')==='position' && $nowMs<=(int)($own['until']??0)) {
                    $current=$this->EstimateOwnPhysicalPosition($channel,$own,$nowMs);
                } else {
                    $id=$this->FindManagedVariableID($ident); $current=$id>0?(int)GetValue($id):0;
                }
                $current=max(0,min(100,$current));
                if ($target===$current) { $this->SetMotorPosition($channel,$target); return; }
                $direction=$target>$current?'down':'up';
                if ($target===0 || $target===100) {
                    $command=$target===0?'on':'off';
                    $duration=$direction==='down'
                        ? (int)round((100-$current)*$this->EffectiveMotorTime($channel,'down')/100)
                        : (int)round($current*$this->EffectiveMotorTime($channel,'up')/100);
                    $duration=max(500,$duration)+1500;
                } else {
                    $duration=$direction==='down'
                        ? (int)round(($target-$current)*$this->EffectiveMotorTime($channel,'down')/100)
                        : (int)round(($current-$target)*$this->EffectiveMotorTime($channel,'up')/100);
                    $duration=max(100,min(32000,$duration));

                    // Die originale zeptrionAIR-App faehrt Zwischenpositionen nicht
                    // mit move_open_xxx/move_close_xxx an. Der Mitschnitt zeigt:
                    //   runter: off -> Fahrzeit -> on
                    //   rauf:   on  -> Fahrzeit -> off
                    // Diese Bedienart ist wichtig, damit der Aktor seine interne
                    // Position fuer ein anschliessendes store_sX korrekt fuehrt.
                    $command=$direction==='down'?'off':'on';
                }
                if ($this->SendUserCommand($channel,$command)) {
                    $motorState=[
                        'type'=>'position','startMs'=>$nowMs,'until'=>$nowMs+$duration,
                        'startPosition'=>$current,'target'=>$target,'direction'=>$direction
                    ];
                    // Nur Zwischenpositionen werden wie in der Original-App durch
                    // den entgegengesetzten on/off-Befehl nach der berechneten
                    // Fahrzeit gestoppt. Endlagen laufen weiterhin bis zum Anschlag.
                    if ($target>0 && $target<100) {
                        $motorState['stopCommand']=$direction==='down'?'on':'off';
                    }
                    $this->SetOwnMotorState($channel,$motorState);
                    $this->SetMotorPosition($channel,$target);
                    // Die Bedienungsvariable zeigt auch bei Bedienung über die
                    // native Positionsvariable die zuletzt ausgeführte Aktion.
                    $this->SyncMotorCommandStatus($channel, $target === 0 ? 0 : ($target === 100 ? 4 : 2));
                    if (strtolower($this->ReadPropertyString('Channel'.$channel.'Type'))==='shutter') {
                        $this->SetValueIfChanged('Ch'.$channel.'Lamella',$direction==='down'?0:100);
                    }
                    $this->SendDebug('ROLLO SOLL','ch'.$channel.' physisch~'.$current.'% -> Soll '.$target.'% | '.$direction.' | '.$duration.'ms',0);
                }
                return;
            case 'Lamella':
                $target=max(0,min(100,(int)$Value));
                $ident='Ch'.$channel.'Lamella';
                $id=$this->FindManagedVariableID($ident);
                $current=$id>0?(int)GetValue($id):0;
                $this->QueueOrStartLamella($channel, $target, $current);
                return;
            case 'Switch':
                $command = (bool)$Value ? 'on' : 'off';
                if ($this->SendUserCommand($channel, $command)) {
                    $this->SetValue($Ident, (bool)$Value);
                }
                return;
            case 'Command':
                $value = (int)$Value;
                $type = strtolower($this->ReadPropertyString('Channel' . $channel . 'Type'));

                // Bei Rollo und Markise liegen S1-S4 direkt in der Bedienungsvariable.
                // 11..14 sind interne Werte für S1..S4 und kollidieren nicht mit
                // den bestehenden Fahr-/Lamellenbefehlen 0..4.
                if (in_array($type, ['shutter', 'awning'], true) && $value >= 11 && $value <= 14) {
                    $scene = $value - 10;
                    if ($this->SendUserCommand($channel, 'recall_s' . $scene)) {
                        $this->SetValueIfChanged((string)$Ident, $value);
                        $referenceJSON = $this->GetSceneReferenceData($channel, $scene);
                        $reference = json_decode($referenceJSON, true);
                        if (is_array($reference) && $reference !== []) {
                            $this->ScheduleSceneReferenceLocked($referenceJSON);
                        }
                    }
                    return;
                }

                if ($type === 'dimmer') {
                    // Wie bei Rollo/Markise werden sichtbare S1-S4 direkt an die
                    // bestehende Bedienungsvariable angehängt. Die Variable selbst
                    // bleibt erhalten, damit bestehende Verknüpfungen stabil bleiben.
                    if ($value >= 11 && $value <= 14) {
                        $scene = $value - 10;
                        if ($this->SendUserCommand($channel, 'recall_s' . $scene)) {
                            $this->SetValueIfChanged((string)$Ident, $value);
                            $referenceJSON = $this->GetSceneReferenceData($channel, $scene);
                            $reference = json_decode($referenceJSON, true);
                            if (is_array($reference) && $reference !== []) {
                                $this->ScheduleSceneReferenceLocked($referenceJSON);
                            }
                        }
                        return;
                    }
                    $commands = [
                        0 => 'dim_up',
                        2 => 'stop',
                        4 => 'dim_down'
                    ];
                    if (!isset($commands[$value])) {
                        throw new InvalidArgumentException('Unbekannter Dimmer-Befehl');
                    }
                    if ($this->SendUserCommand($channel, $commands[$value])) {
                        $this->SetValueIfChanged((string)$Ident, $value);
                        // chnotify liefert beim Dimmer nur EIN/AUS, keinen verlässlichen
                        // Prozentwert. Deshalb den Level beim manuellen Hoch-/Runterdimmen
                        // bewusst nicht schätzen oder verändern.
                        if ($value === 0) {
                            $this->SetValueIfChanged('Ch' . $channel . 'DimmerSwitch', true);
                        }
                    }
                    return;
                }

                if ($type === 'awning') {
                    $commands = [
                        0 => 'on',
                        2 => 'stop',
                        4 => 'off'
                    ];
                    if (!isset($commands[$value])) {
                        throw new InvalidArgumentException('Unbekannter Markisen-Befehl');
                    }
                    if ($value === 0 || $value === 4) {
                        // Hoch/Tief aus der Bedienungsvariable muss exakt dieselbe
                        // interne Fahrverfolgung wie die Positionsvariable nutzen.
                        if (!$this->StartCommandEndPositionMove($channel, $value === 0 ? 0 : 100)) return;
                        $this->SetValueIfChanged((string)$Ident, $value);
                    } elseif ($this->SendUserCommand($channel, $commands[$value])) {
                        $this->SetValueIfChanged((string)$Ident, $value);
                    }
                    return;
                }

                if ($value === 1 || $value === 3) {
                    $id = $this->FindManagedVariableID('Ch' . $channel . 'Lamella');
                    $current = $id > 0 ? (int)GetValue($id) : ($value === 1 ? 0 : 100);
                    $target = max(0, min(100, $current + ($value === 1 ? 33 : -33)));
                    $this->QueueOrStartLamella($channel, $target, $current, $value);
                    return;
                }
                $commands = [
                    0 => 'on',
                    2 => 'stop',
                    4 => 'off'
                ];
                if (!isset($commands[$value])) {
                    throw new InvalidArgumentException('Unbekannter Store-Befehl');
                }
                if ($value === 0 || $value === 4) {
                    // Hoch/Tief über Bedienung: Startposition, Richtung, Ziel und
                    // erwartete Fahrzeit wie bei Position 0/100 verfolgen.
                    if (!$this->StartCommandEndPositionMove($channel, $value === 0 ? 0 : 100)) return;
                    $this->SetValueIfChanged((string)$Ident, $value);
                    return;
                }
                if ($this->SendUserCommand($channel, $commands[$value])) {
                    $this->SetValueIfChanged((string)$Ident, $value);
                    $this->ClearOwnMotorState($channel);
                }
                return;
            case 'Scene':
                $scene = (int)$Value;
                if ($scene === 0) {
                    $this->SetValueIfChanged((string)$Ident, 0);
                    return;
                }
                if ($scene < 1 || $scene > 4) {
                    throw new InvalidArgumentException('Szene muss zwischen 1 und 4 liegen');
                }
                if ($this->SendUserCommand($channel, 'recall_s' . $scene)) {
                    $this->SetValueIfChanged((string)$Ident, $scene);
                    $this->SyncMotorSceneCommandStatus($channel, $scene);

                    // Auch beim direkten Aufruf über die IP-Symcon-Szenenvariable
                    // die zu S1-S4 gespeicherte Referenz synchronisieren.
                    $referenceJSON = $this->GetSceneReferenceData($channel, $scene);
                    $reference = json_decode($referenceJSON, true);
                    if (is_array($reference) && $reference !== []) {
                        $this->ScheduleSceneReferenceLocked($referenceJSON);
                    }
                }
                return;
        }
    }
    public function SendCommand(int $Channel, string $Command): bool
    {
        $lock = 'ZEPA_Motion_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 3000)) return false;
        try {
            return $this->SendUserCommand($Channel, $Command);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    // Called under the motion lock. A failed replacement must leave its predecessor intact.
    private function SendUserCommand(int $channel, string $command): bool
    {
        if (!$this->TransmitCommand($channel, $command)) return false;
        if (!preg_match('/^(store|delete)_s/', $command)) {
            $this->CancelSceneReference($channel);
            $this->ClearOwnMotorState($channel);
            $state = $this->ReadMotorState();
            if (isset($state[$channel])) {
                unset($state[$channel]);
                $this->WriteMotorState($state);
            }
        }
        return true;
    }

    private function CancelSceneReference(int $channel): void
    {
        $pending = json_decode($this->ReadAttributeString('PendingSceneReferences'), true);
        if (!is_array($pending) || !$pending) return;
        $remaining = array_values(array_filter($pending, static fn($item): bool =>
            (int)($item['reference']['channel'] ?? 0) !== $channel
        ));
        if (count($remaining) === count($pending)) return;
        $this->WriteAttributeString('PendingSceneReferences', json_encode($remaining));
        if (!$remaining) $this->SetTimerInterval('SceneReferenceTimer', 0);
    }

    protected function TransmitCommand(int $Channel, string $Command): bool
    {
        $this->ValidateChannel($Channel);
        $this->ValidateCommand($Command);
        $host = trim($this->ReadPropertyString('Host'));
        if ($host === '') {
            throw new RuntimeException('Kein Host konfiguriert');
        }
        $lockName = 'ZEPA_HTTP_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lockName, 3000)) {
            $this->SendDebug('SendCommand', 'Nicht gesendet – Gerätekommunikation ist belegt', 0);
            return false;
        }
        try {
            $url = 'http://' . $host . '/zrap/chctrl/ch' . $Channel;
            $this->SendDebug('SendCommand', 'POST ' . $url . ' cmd=' . $Command, 0);
            $curl = curl_init();
            if ($curl === false) {
                throw new RuntimeException('cURL konnte nicht initialisiert werden');
            }
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => http_build_query(['cmd' => $Command]),
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Connection: close']
            ]);
            $response = curl_exec($curl);
            $error = curl_error($curl);
            $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            $success = $response !== false && $httpCode >= 200 && $httpCode < 400;
            $this->SendDebug(
                'SendCommand',
                'HTTP ' . $httpCode . ($error !== '' ? ' / ' . $error : '') . ' / Antwort: ' . (string)$response,
                0
            );
            if (!$success) {
                return false;
            }
            return true;
        } finally {
            IPS_SemaphoreLeave($lockName);
        }
    }
    public function SwitchLight(int $Channel, bool $State): bool
    {
        return $this->SendCommand($Channel, $State ? 'on' : 'off');
    }
    public function ToggleLight(int $Channel): bool
    {
        return $this->SendCommand($Channel, 'toggle');
    }
    public function DimUp(int $Channel): bool
    {
        return $this->SendCommand($Channel, 'dim_up');
    }
    public function DimDown(int $Channel): bool
    {
        return $this->SendCommand($Channel, 'dim_down');
    }
    public function Stop(int $Channel): bool
    {
        return $this->SendCommand($Channel, 'stop');
    }
    public function Open(int $Channel): bool
    {
        return $this->SendCommand($Channel, 'open');
    }
    public function Close(int $Channel): bool
    {
        return $this->SendCommand($Channel, 'close');
    }
    public function MoveOpen(int $Channel, int $Milliseconds = 0): bool
    {
        return $this->SendCommand($Channel, $this->TimedCommand('move_open', $Milliseconds));
    }
    public function MoveClose(int $Channel, int $Milliseconds = 0): bool
    {
        return $this->SendCommand($Channel, $this->TimedCommand('move_close', $Milliseconds));
    }
    public function Dim(int $Channel, string $Direction, int $Milliseconds = 0): bool
    {
        $direction = strtolower(trim($Direction));
        if (!in_array($direction, ['up', 'down'], true)) {
            throw new InvalidArgumentException('Direction muss "up" oder "down" sein');
        }
        return $this->SendCommand(
            $Channel,
            $this->TimedCommand($direction === 'up' ? 'dim_up' : 'dim_down', $Milliseconds)
        );
    }
    public function RecallScene(int $Channel, int $Scene): bool
    {
        return $this->SceneCommand($Channel, 'recall', $Scene);
    }
    public function ResetSceneVariables(): void
    {
        $this->SetTimerInterval('SceneResetTimer', 0);
        for ($channel = 1; $channel <= 4; $channel++) {
            $ident = 'Ch' . $channel . 'Scene';
            $id = @$this->GetIDForIdent($ident);
            if ($id > 0) {
                $this->SetValueIfChanged($ident, 0);
            }
        }
    }
    public function StoreScene(int $Channel, int $Scene): bool
    {
        $ok = $this->SceneCommand($Channel, 'store', $Scene);
        if ($ok) {
            $this->CaptureSceneReference($Channel, $Scene);
            $referenceText = $this->FormatSceneReference($Channel, $Scene);
            if ($referenceText !== '') {
                $this->UpdateFormField(
                    'Channel' . $Channel . 'Scene' . $Scene . 'Reference',
                    'caption',
                    'Gespeichert: ' . $referenceText
                );
            }
        }
        return $ok;
    }
    public function DeleteScene(int $Channel, int $Scene): bool
    {
        $ok = $this->SceneCommand($Channel, 'delete', $Scene);
        if ($ok) {
            $references = json_decode($this->ReadAttributeString('SceneReferences'), true);
            if (!is_array($references)) $references = [];
            unset($references[$Channel . ':' . $Scene]);
            $this->WriteAttributeString('SceneReferences', json_encode($references, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $type = strtolower($this->ReadPropertyString('Channel' . $Channel . 'Type'));
            if (in_array($type, ['dimmer', 'shutter', 'awning'], true)) {
                $this->UpdateFormField(
                    'Channel' . $Channel . 'Scene' . $Scene . 'Reference',
                    'caption',
                    'Gespeichert: –'
                );
            }
        }
        return $ok;
    }
    private function CaptureSceneReference(int $channel, int $scene): void
    {
        $type = strtolower($this->ReadPropertyString('Channel' . $channel . 'Type'));
        if (!in_array($type, ['dimmer', 'shutter', 'awning'], true)) return;
        $ref = ['type' => $type, 'channel' => $channel, 'scene' => $scene];
        if ($type === 'dimmer') {
            $id = $this->FindManagedVariableID('Ch' . $channel . 'Level');
            if ($id <= 0) return;
            $ref['level'] = max(0, min(100, (int)GetValue($id)));
            $switchID = $this->FindManagedVariableID('Ch' . $channel . 'DimmerSwitch');
            $ref['on'] = $switchID > 0 ? (bool)GetValue($switchID) : $ref['level'] > 0;
        } else {
            $id = $this->FindManagedVariableID('Ch' . $channel . 'Position');
            if ($id <= 0) return;
            $ref['position'] = max(0, min(100, (int)GetValue($id)));
            if ($type === 'shutter') {
                $lid = $this->FindManagedVariableID('Ch' . $channel . 'Lamella');
                if ($lid > 0) $ref['lamella'] = max(0, min(100, (int)GetValue($lid)));
            }
        }
        $references = json_decode($this->ReadAttributeString('SceneReferences'), true);
        if (!is_array($references)) $references = [];
        $references[$channel . ':' . $scene] = $ref;
        $this->WriteAttributeString('SceneReferences', json_encode($references, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    private function FormatSceneReference(int $channel, int $scene): string
    {
        $ref = json_decode($this->GetSceneReferenceData($channel, $scene), true);
        if (!is_array($ref) || $ref === []) return '';
        $type = (string)($ref['type'] ?? '');
        if ($type === 'dimmer') return (int)($ref['level'] ?? 0) . ' %' . (array_key_exists('on', $ref) && !$ref['on'] ? ' (Aus)' : '');
        if ($type === 'shutter') return (int)($ref['position'] ?? 0) . ' % / Lamelle ' . (int)($ref['lamella'] ?? 0) . ' %';
        if ($type === 'awning') return (int)($ref['position'] ?? 0) . ' %';
        return '';
    }
    public function GetSceneReferenceData(int $Channel, int $Scene): string
    {
        $references = json_decode($this->ReadAttributeString('SceneReferences'), true);
        if (!is_array($references)) return '{}';
        $ref = $references[$Channel . ':' . $Scene] ?? null;
        return is_array($ref) ? json_encode($ref, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '{}';
    }
    private function SceneCommand(int $channel, string $action, int $scene): bool
    {
        if ($scene < 1 || $scene > 4) {
            throw new InvalidArgumentException('Szene muss zwischen 1 und 4 liegen');
        }
        return $this->SendCommand($channel, $action . '_s' . $scene);
    }
    private function TimedCommand(string $command, int $milliseconds): string
    {
        if ($milliseconds === 0) {
            return $command;
        }
        if ($milliseconds < 100 || $milliseconds > 32000) {
            throw new InvalidArgumentException('Zeit muss zwischen 100 und 32000 ms liegen');
        }
        return $command . '_' . $milliseconds;
    }
    private function ValidateCommand(string $command): void
    {
        $simple = ['stop', 'on', 'off', 'toggle', 'dim_up', 'dim_down', 'close', 'open', 'move_close', 'move_open'];
        if (in_array($command, $simple, true)) {
            return;
        }
        if (preg_match('/^(recall|store|delete)_s[1-4]$/', $command)) {
            return;
        }
        if (preg_match('/^(dim_up|dim_down|move_open|move_close)_(\d{3,5})$/', $command, $m)) {
            $time = (int)$m[2];
            if ($time >= 100 && $time <= 32000) {
                return;
            }
        }
        throw new InvalidArgumentException('Nicht unterstützter zeptrionAIR-Befehl: ' . $command);
    }
    private function ValidateChannel(int $channel): void
    {
        $max = max(1, min(4, $this->ReadPropertyInteger('Channels')));
        if ($channel < 1 || $channel > $max) {
            throw new InvalidArgumentException('Kanal ' . $channel . ' ist bei diesem Gerät nicht vorhanden');
        }
    }
    private function HttpXmlGet(string $path, int $timeoutMs = 2500): ?array
    {
        $this->WriteAttributeBoolean('LastRequestSkipped', false);
        $lockPrefix = $path === '/zrap/chnotify' ? 'ZEPA_NOTIFY_' : 'ZEPA_HTTP_';
        $lockName = $lockPrefix . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lockName, 0)) {
            $this->WriteAttributeBoolean('LastRequestSkipped', true);
            return null;
        }
        try {
            $host = trim($this->ReadPropertyString('Host'));
            if ($host === '') {
                return null;
            }
            $url = 'http://' . $host . $path;
            $curl = curl_init();
            if ($curl === false) {
                return null;
            }
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 1000,
                CURLOPT_TIMEOUT_MS => $timeoutMs,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => ['Connection: close']
            ]);
            $response = curl_exec($curl);
            $error = curl_error($curl);
            $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            if ($response === false || $error !== '' || $httpCode < 200 || $httpCode >= 400 || trim((string)$response) === '') {
                $this->SendDebug('HTTP Fehler', $url . ' / HTTP ' . $httpCode . ($error !== '' ? ' / ' . $error : ''), 0);
                return null;
            }
            libxml_use_internal_errors(true);
            $xml = simplexml_load_string((string)$response, 'SimpleXMLElement', LIBXML_NOCDATA);
            if ($xml === false) {
                libxml_clear_errors();
                $this->SendDebug('HTTP Fehler', 'Ungültiges XML von ' . $url, 0);
                return null;
            }
            $json = json_encode($xml, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $data = json_decode((string)$json, true);
            return is_array($data) ? $data : null;
        } finally {
            IPS_SemaphoreLeave($lockName);
        }
    }
    public function NotifyTick(): void
    {
        // FIX8: chnotify is handled by the Splitter/Client Socket.
        // No long-poll and no recovery polling timer in the device instance.
        $this->SetTimerInterval('NotifyTimer', 0);
    }

    public function ProcessNotifyData(string $payload): void
    {
        $data = $this->DecodeNotifyXml($payload, null);
        if ($data !== null) $this->ApplyNotifyValues($data, null);
    }

    private function DecodeNotifyXml(string $payload, ?string $expected): ?array
    {
        if (strlen($payload) > self::NOTIFY_BODY_LIMIT || str_contains($payload, "\0")
            || stripos($payload, '<!DOCTYPE') !== false) return null;
        $xml = @simplexml_load_string(trim($payload), 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        if ($xml === false || !in_array($xml->getName(), ['chscan','chnotify'], true)
            || ($expected !== null && $xml->getName() !== $expected) || trim((string)$xml) !== '') return null;
        $values = [];
        foreach ($xml->children() as $name => $node) {
            if (!preg_match('/^ch([1-4])$/D', $name, $m) || isset($values[$m[1]])) return null;
            $raw = trim((string)$node->val);
            if (!isset($node->val) || count($node->val) !== 1 || !preg_match('/^(?:-1|[0-9]{1,3})$/D', $raw) || (int)$raw > 100) return null;
            $values[(int)$m[1]] = (int)$raw;
        }
        // A 30-second long-poll heartbeat may contain no changed channels.
        return $values || $xml->getName() === 'chnotify' ? $values : null;
    }

    private function ApplyNotifyValues(array $data, ?string $generation): void
    {
        $max = max(1, min(4, $this->ReadPropertyInteger('Channels')));
        foreach ($data as $channel => $value) {
            if ($channel > $max) continue;
            if ($generation !== null && $this->GetBuffer('NotifyGeneration') !== $generation) return;
            if ($this->ReadPropertyBoolean('ShowChannelActualValues')) {
                $this->SetValueIfChanged('Ch' . $channel . 'ActualValue', $value);
            }
            if ($value < 0) continue; // Unknown values only affect diagnostics.
            $type = strtolower($this->ReadPropertyString('Channel' . $channel . 'Type'));
            $this->SendDebug('CHNOTIFY EVENT', 'ch' . $channel . '=' . $value . ' | ' . $type, 0);
            if ($generation !== null && $this->GetBuffer('NotifyGeneration') !== $generation) return;
            if (in_array($type, ['shutter', 'awning'], true)) {
                $this->ProcessMotorNotify($channel, $value);
            } elseif ($type === 'light') {
                $this->SetValueIfChanged('Ch' . $channel . 'Switch', $value > 0);
            } elseif ($type === 'dimmer') {
                $this->SetValueIfChanged('Ch' . $channel . 'DimmerSwitch', $value > 0);
            }
        }
    }

    public function StartTravelLearning(int $Channel): string
    {
        $lock = 'ZEPA_Motion_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 3000)) {
            return 'Gerätebedienung belegt';
        }
        try {
            return $this->StartTravelLearningLocked($Channel);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function StartTravelLearningLocked(int $Channel): string
    {
        $this->ValidateChannel($Channel);
        $type = strtolower($this->ReadPropertyString('Channel' . $Channel . 'Type'));
        if (!in_array($type, ['shutter', 'awning'], true)) {
            return 'Einlernen ist nur bei Rollo oder Markise möglich.';
        }
        $state = $this->ReadMotorState();
        if (isset($this->GetOwnMotorState($Channel)['stopCommand'])) return 'Bitte die laufende Fahrt zuerst stoppen.';
        if (!$this->HasHealthyNotifyConnection()) return 'Einlernen benötigt eine aktive Statusverbindung.';
        foreach ($state as $otherChannel => $otherState) {
            if (!is_array($otherState)) continue;
            $otherLearn=(string)($otherState['learnState']??'idle');
            if ($otherLearn!=='' && $otherLearn!=='idle') {
                return 'Einlernen nicht gestartet: Kanal '.$otherChannel.' wird bereits eingelernt.';
            }
        }
        $key = (string)$Channel;
        $state[$key] = [
            'learnState' => 'reference_wait_start',
            'learnDeadline' => $this->LearningDeadline($Channel),
            'learnStartMs' => 0,
            'moving' => false,
            'direction' => '',
            'commandDirection' => 'up',
            'commandTarget' => 0
        ];
        $this->WriteMotorState($state);
        $this->SetBuffer('LearningInterrupted', '0');
        $this->SendDebug('LERNEN', 'ch' . $Channel . ': START -> zuerst HOCH bis Endanschlag', 0);
        if (!$this->TransmitCommand($Channel, 'open')) {
            $state = $this->ReadMotorState();
            $state[$key]['learnState'] = 'idle';
            $this->WriteMotorState($state);
            $this->SetTimerInterval('LearnKickTimer', 0);
            return 'Einlernen konnte nicht gestartet werden.';
        }

        // Die Referenzfahrt kann bereits am oberen Endanschlag starten. In diesem
        // Fall erzeugt zeptrionAIR kein ch=100 START-Ereignis. Nach zwei Sekunden
        // prüfen wir deshalb ausschließlich diesen Sonderfall und starten dann die
        // RUNTER-Messfahrt. Die bestehende chnotify-/Socket-Logik bleibt unverändert.
        $this->CancelSceneReference($Channel);
        $this->ClearOwnMotorState($Channel);
        $this->SetTimerInterval('LearnKickTimer', 2000);
        return 'Einlernen gestartet: HOCH Referenz → RUNTER messen → HOCH messen.';
    }

    private function LearningDeadline(int $channel): int
    {
        $full = max($this->EffectiveMotorTime($channel, 'up'), $this->EffectiveMotorTime($channel, 'down'));
        return time() + max(120, (int)ceil($full / 500) + 10);
    }

    private function AbortLearning(int $channel): void
    {
        $state = $this->ReadMotorState();
        unset($state[$channel]);
        $this->WriteMotorState($state);
        $this->SetTimerInterval('LearnKickTimer', 0);
        $this->LogMessage('Einlernen abgebrochen auf Kanal ' . $channel . '. Bisherige Fahrzeiten bleiben erhalten.', KL_ERROR);
    }

    public function LearnKickTick(): void
    {
        $lock = 'ZEPA_Motion_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 0)) {
            return;
        }
        try {
            $this->LearnKickTickLocked();
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function LearnKickTickLocked(): void
    {
        $this->SetTimerInterval('LearnKickTimer', 0);
        $state = $this->ReadMotorState();

        foreach ($state as $key => $m) {
            if (!is_array($m) || ($m['learnState'] ?? 'idle') === 'idle') continue;
            if (!$this->HasActiveParent() || $this->GetBuffer('NotifyOnline') !== '1'
                || $this->GetBuffer('LearningInterrupted') === '1' || time() >= ($m['learnDeadline'] ?? 0)) {
                $this->AbortLearning((int)$key);
                return;
            }
            $this->SetTimerInterval('LearnKickTimer', 2000);
            if ($m['learnState'] !== 'reference_wait_start') return;

            $channel = (int)$key;
            if ($channel < 1) {
                continue;
            }

            // Kein START nach OPEN: Der Behang war bereits oben. Damit ist der
            // obere Endanschlag unser Synchronpunkt; nun die vollständige
            // Abwärtsfahrt messen.
            $this->SetMotorPosition($channel, 0);
            $m['learnState'] = 'down_wait_start';
            $m['learnStartMs'] = 0;
            $m['commandDirection'] = 'down';
            $m['commandTarget'] = 100;
            $state[$key] = $m;
            $this->WriteMotorState($state);

            $this->SendDebug('LERNEN', 'ch'.$channel.': kein HOCH-Start erkannt -> oberer Anschlag angenommen -> RUNTER Messfahrt', 0);
            if (!$this->TransmitCommand($channel, 'close')) {
                $this->AbortLearning($channel);
            }
            return;
        }
    }

    private function ProcessMotorNotify(int $channel, int $value): void
    {
        $lock = 'ZEPA_Motion_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 14000)) {
            throw new RuntimeException('Motorstatus konnte nicht verarbeitet werden');
        }
        try {
            $this->ProcessMotorNotifyLocked($channel, $value);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function ProcessMotorNotifyLocked(int $channel, int $value): void
    {
        if ($value !== 0 && $value !== 100) return;
        $state = $this->ReadMotorState();
        $key = (string)$channel;
        $m = is_array($state[$key] ?? null) ? $state[$key] : [];
        $learn = (string)($m['learnState'] ?? 'idle');
        $now = (int)round(microtime(true) * 1000);

        if ($learn !== '' && $learn !== 'idle') {
            if ($this->GetBuffer('LearningInterrupted') === '1' || time() >= ($m['learnDeadline'] ?? 0)) {
                $this->AbortLearning($channel);
                return;
            }
            if ($value === 100) {
                if ($learn === 'reference_wait_start') {

                    $m['learnState']='reference_running'; $m['learnStartMs']=$now;
                    $this->SendDebug('LERNEN','ch'.$channel.': Referenzfahrt HOCH läuft',0);
                } elseif ($learn === 'down_wait_start') {
                    $m['learnState']='down_running'; $m['learnStartMs']=$now;
                    $this->SendDebug('LERNEN','ch'.$channel.': RUNTER Zeitmessung gestartet',0);
                } elseif ($learn === 'up_wait_start') {
                    $m['learnState']='up_running'; $m['learnStartMs']=$now;
                    $this->SendDebug('LERNEN','ch'.$channel.': HOCH Zeitmessung gestartet',0);
                }
                $state[$key]=$m; $this->WriteMotorState($state); return;
            }
            if ($learn === 'reference_running') {
                $this->SetMotorPosition($channel,0);
                $m['learnState']='down_wait_start'; $m['learnStartMs']=0;
                $m['learnDeadline'] = $this->LearningDeadline($channel);
                $state[$key]=$m; $this->WriteMotorState($state);
                $this->SendDebug('LERNEN','ch'.$channel.': oberer Anschlag = 0% -> RUNTER Messfahrt',0);
                if (!$this->TransmitCommand($channel, 'close')) $this->AbortLearning($channel);
                return;
            }
            if ($learn === 'down_running') {
                $elapsed=max(1,$now-(int)($m['learnStartMs']??$now));
                if ($elapsed < 100) { $this->AbortLearning($channel); return; }
                $m['learnedDownMs'] = $elapsed;
                $m['learnDeadline'] = $this->LearningDeadline($channel);
                $this->SetMotorPosition($channel,100);
                $m['learnState']='up_wait_start'; $m['learnStartMs']=0;
                $state[$key]=$m; $this->WriteMotorState($state);
                $this->SendDebug('LERNEN','ch'.$channel.': RUNTER='.number_format($elapsed/1000,3,'.','').'s -> 100% | HOCH Messfahrt',0);
                if (!$this->TransmitCommand($channel, 'open')) $this->AbortLearning($channel);
                return;
            }
            if ($learn === 'up_running') {
                $elapsed=max(1,$now-(int)($m['learnStartMs']??$now));
                if ($elapsed < 100 || ($m['learnedDownMs'] ?? 0) < 100) {
                    $this->AbortLearning($channel);
                    return;
                }
                $times = $this->ReadLearnedMotorTimes();
                $times[$key] = ['up' => $elapsed, 'down' => $m['learnedDownMs']];
                $this->WriteAttributeString('MotorLearnedTimes', json_encode($times));
                unset($m['learnedDownMs'], $m['learnDeadline']);
                $this->SetTimerInterval('LearnKickTimer', 0);
                $this->SetMotorPosition($channel,0);
                $m['learnState']='idle'; $m['learnStartMs']=0; $m['lastDirection']='up';
                unset($m['commandDirection'],$m['commandTarget']);
                $state[$key]=$m; $this->WriteMotorState($state);
                $t=$this->ReadLearnedMotorTimes()[$key]??[];
                // Die gemessenen Werte zusätzlich dauerhaft in die sichtbare
                // Instanzkonfiguration übernehmen. Die Attribute bleiben die
                // Laufzeitquelle; die Properties zeigen danach denselben Stand.
                $learnedUp=max(100,(int)($t['up']??$elapsed));
                $learnedDown=max(100,(int)($t['down']??0));
                IPS_SetProperty($this->InstanceID, 'Channel'.$channel.'UpTimeMs', $learnedUp);
                IPS_SetProperty($this->InstanceID, 'Channel'.$channel.'DownTimeMs', $learnedDown);
                // IPS_SetProperty schreibt die neue Konfiguration zunächst nur vor.
                // Erst ApplyChanges übernimmt sie dauerhaft und aktualisiert auch
                // die im Konfigurationsformular sichtbaren NumberSpinner.
                IPS_ApplyChanges($this->InstanceID);
                $this->SendDebug('LERNEN','ch'.$channel.': FERTIG | RUNTER '.number_format($learnedDown/1000,3,'.','').'s | HOCH '.number_format($learnedUp/1000,3,'.','').'s | Werte dauerhaft in Konfiguration übernommen | Position 0%',0);
                return;
            }
            return;
        }

        // Während eine gespeicherte S1-S4-Referenzfahrt läuft, darf chnotify
        // keine Zwischenposition in die Symcon-Variable schreiben. Die endgültige
        // Position/Lamelle wird erst nach dem vollständig erkannten Referenzvorgang gesetzt.
        if ($this->IsSceneReferencePendingForChannel($channel)) {
            // Während des Szenenabrufs darf chnotify keine Zwischenposition in
            // die normalen Rollo-/Markisenvariablen schreiben. Die Ereignisse
            // dienen hier ausschließlich dazu, das reale Ende der von zeptrion
            // selbst ausgeführten Szene zu erkennen.
            $this->ObserveSceneReferenceNotify($channel, $value);
            return;
        }

        // chnotify waehrend einer EIGENEN Variablenbedienung ist ausschliesslich
        // Rueckmeldung. Es darf weder Position noch Blende schreiben.
        $own=$this->GetOwnMotorState($channel);
        if ((bool)($own['active']??false)) {
            $until=(int)($own['until']??0);
            if ($now <= $until || isset($own['stopCommand']) || ($own['stopFailed'] ?? false)) {
                $this->SendDebug('OWN MOTOR','ch'.$channel.' chnotify Event='.$value.' ignoriert fuer Variablen | Typ='.(string)($own['type']??''),0);
                return;
            }
            $this->ClearOwnMotorState($channel);
        }

        if ($value === 100) {
            if ((bool)($m['moving'] ?? false)) return; // Repeated running notifications are not new starts.
            $position=array_key_exists('commandStartPosition',$m) ? max(0,min(100,(int)$m['commandStartPosition'])) : $this->GetMotorPosition($channel);
            $direction=(string)($m['commandDirection']??'');
            if ($direction==='') {
                // Externer Schalter: An den Endlagen ist die Richtung physisch
                // eindeutig. 100%=unten -> nur HOCH moeglich; 0%=oben -> nur
                // RUNTER moeglich. (Positionsskala: 0 offen/oben, 100 unten.)
                $direction=$position===100?'up':($position===0?'down':'unknown');
            }
            $type=strtolower($this->ReadPropertyString('Channel'.$channel.'Type'));
            if ($type==='shutter') {
                $lid=$this->FindManagedVariableID('Ch'.$channel.'Lamella');
                $lamella=$lid>0?max(0,min(100,(int)GetValue($lid))):0;

                // Untere Endlage: Position ist bereits 100 %, Lamelle aber noch
                // nicht vollstaendig geschlossen. Dann behandeln wir den externen
                // Tastendruck als Wunsch "ganz schliessen". chnotify liefert keine
                // Richtung, deshalb ist hier der gespeicherte Zustand entscheidend.
                if (!array_key_exists('commandDirection',$m) && $position===100 && $lamella!==0) {
                    // Noch nicht auf "down" festlegen. chnotify kennt die Richtung
                    // nicht; erst die Laufzeit beim STOP entscheidet.
                    $m['forceCloseAtBottom']=true;
                    $m['forceCloseStartLamella']=$lamella;
                    $this->SendDebug(
                        'ROLLO ENDSCHLIESSEN',
                        'ch'.$channel.' START-KANDIDAT | Position=100% | Lamelle='.$lamella.'% | Richtung noch offen',
                        0
                    );
                } else {
                    unset($m['forceCloseAtBottom']);
                    if ($direction==='down') $this->SetValueIfChanged('Ch'.$channel.'Lamella',0);
                    elseif ($direction==='up') $this->SetValueIfChanged('Ch'.$channel.'Lamella',100);
                }
            }
            $m['moving']=true; $m['moveStartMs']=$now; $m['direction']=$direction;
            $state[$key]=$m; $this->WriteMotorState($state);
            $this->SendDebug('ROLLO','ch'.$channel.' START | Position='.$position.'% | Richtung='.$direction,0);
            return;
        }
        if (!(bool)($m['moving']??false)) return;

        $elapsed=max(0,$now-(int)($m['moveStartMs']??$now));
        $position=array_key_exists('commandStartPosition',$m) ? max(0,min(100,(int)$m['commandStartPosition'])) : $this->GetMotorPosition($channel);
        $direction=(string)($m['direction']??'unknown');
        $commandTarget=array_key_exists('commandTarget',$m)?(int)$m['commandTarget']:null;
        $up=$this->EffectiveMotorTime($channel,'up');
        $down=$this->EffectiveMotorTime($channel,'down');
        $expectUp=(int)round($position*$up/100);
        $expectDown=(int)round((100-$position)*$down/100);
        $errUp=abs($elapsed-$expectUp); $errDown=abs($elapsed-$expectDown);

        $type=strtolower($this->ReadPropertyString('Channel'.$channel.'Type'));
        $lamellaTime=max(100,min(32000,$this->ReadPropertyInteger('Channel'.$channel.'LamellaTimeMs')));
        $lastDirection=(string)($m['lastDirection']??'');

        // Untere Endlage + Lamelle war beim Start != 0:
        // Nicht anhand der Laufzeit entscheiden. Bis der reale Endschalter
        // reagiert, kann der Motor laenger als die konfigurierte Lamellenzeit
        // laufen. Am Ende bleibt der Behang auf 100 % und die Lamelle ist 0 %.
        if ($type==='shutter' && (bool)($m['forceCloseAtBottom']??false)) {
            // Kurze Bewegung: Lamellen/Endschliessen. Laengere Bewegung:
            // bei Position 100% kann sie positionsmaessig nur nach oben gehen.
            $closeLimit=max(2000,$lamellaTime+2000);
            unset($m['forceCloseAtBottom'],$m['forceCloseStartLamella']);

            if ($elapsed <= $closeLimit) {
                $newPosition=100;
                $this->SetMotorPosition($channel,100);
                $this->SetValueIfChanged('Ch'.$channel.'Lamella',0);
                $direction='down';
                $m['moving']=false;
                $m['direction']='';
                $m['lastDirection']='down';
                unset($m['commandDirection'],$m['commandTarget'],$m['commandStartPosition']);
                $state[$key]=$m;
                $this->WriteMotorState($state);
                $this->SendDebug(
                    'ROLLO ENDSCHLIESSEN',
                    'ch'.$channel.' ENDE | '.$elapsed.'ms <= '.$closeLimit.'ms | Position=100% | Lamelle=0%',
                    0
                );
                return;
            }

            $direction='up';
            $this->SendDebug(
                'ROLLO PLAUSI',
                'ch'.$channel.' '.$elapsed.'ms > '.$closeLimit.'ms | Position=100%: down unmoeglich -> up',
                0
            );
        }

        // Externe Fahrt auf Plausibilitaet pruefen:
        // Wenn die beobachtete Laufzeit in der angenommenen Richtung bis zur
        // Endlage gar nicht moeglich ist, die Gegenrichtung verwenden.
        // Eigene Modulfahrten werden hier nicht korrigiert, da deren Richtung
        // durch den gesendeten Befehl bekannt ist.
        if (!array_key_exists('commandDirection',$m)
            && !((bool)($m['forceCloseAtBottom']??false))
            && ($direction==='up'||$direction==='down')) {
            $tolUp=max(1000,(int)round($expectUp*0.10));
            $tolDown=max(1000,(int)round($expectDown*0.10));
            $upPossible=$elapsed<=($expectUp+$tolUp);
            $downPossible=$elapsed<=($expectDown+$tolDown);
            $originalDirection=$direction;

            if ($direction==='down' && !$downPossible && $upPossible) {
                $direction='up';
            } elseif ($direction==='up' && !$upPossible && $downPossible) {
                $direction='down';
            } elseif (!$upPossible && !$downPossible) {
                // Beide Endlagenzeiten wurden ueberschritten: die zeitlich
                // passendere Richtung ist die bessere Naeherung.
                $direction=$errUp<=$errDown?'up':'down';
            }

            if ($direction!==$originalDirection) {
                $this->SendDebug(
                    'ROLLO PLAUSI',
                    'ch'.$channel.' '.$elapsed.'ms | '.$originalDirection.' zeitlich unmoeglich -> '.$direction.
                    ' | maxUp~'.($expectUp+$tolUp).'ms | maxDown~'.($expectDown+$tolDown).'ms',
                    0
                );
            }
        }

        // Kurze EXTERNE Gegenfahrt: nur Blende, keine Positionsaenderung.
        $endPositionForcesTravel =
            ($position===0 && $direction==='down') ||
            ($position===100 && $direction==='up');

        if ($type==='shutter' && !$endPositionForcesTravel && $elapsed>0 && $elapsed<$lamellaTime && ($lastDirection==='down'||$lastDirection==='up')) {
            $direction=$lastDirection==='down'?'up':'down';
            $lid=$this->FindManagedVariableID('Ch'.$channel.'Lamella');
            $cur=$lid>0?max(0,min(100,(int)GetValue($lid))):($lastDirection==='down'?0:100);
            $delta=(int)round($elapsed*100/max(1,$lamellaTime));
            $newLamella=$direction==='up'?min(100,$cur+$delta):max(0,$cur-$delta);
            $this->SetValueIfChanged('Ch'.$channel.'Lamella',$newLamella);
            $newPosition=$position;
            $this->SendDebug('LAMELLE','ch'.$channel.' externe Gegenfahrt '.$elapsed.'ms | '.$newLamella.'% | Position bleibt '.$position.'%',0);
        } else {
            if ($endPositionForcesTravel) {
                $this->SendDebug(
                    'ROLLO ENDSLAGE',
                    'ch'.$channel.' Position='.$position.'% | Richtung='.$direction.' eindeutig | keine Lamellen-Gegenfahrt',
                    0
                );
            }
            $forcedEndStop=null;
            if ($direction==='unknown') {
                $tolUp=max(1000,(int)round($expectUp*0.10));
                $tolDown=max(1000,(int)round($expectDown*0.10));
                $upPossible=$elapsed<=($expectUp+$tolUp);
                $downPossible=$elapsed<=($expectDown+$tolDown);

                // Die Fahrzeit darf eine Richtung ausschliessen, aber nicht allein
                // deshalb eine Richtung beweisen, weil ein Endanschlag zeitlich
                // erreichbar waere. Sind beide Richtungen noch moeglich, verwenden
                // wir die letzte bekannte externe Fahrtrichtung als beste Information.
                if (!$upPossible && $downPossible) {
                    $direction='down';
                    $reason='up zeitlich unmoeglich';
                } elseif (!$downPossible && $upPossible) {
                    $direction='up';
                    $reason='down zeitlich unmoeglich';
                } elseif ($upPossible && $downPossible && ($lastDirection==='up'||$lastDirection==='down')) {
                    $direction=$lastDirection;
                    $reason='beide moeglich, letzte Richtung';
                } else {
                    // Keine eindeutige Ausschlussentscheidung moeglich. Falls keine
                    // letzte Richtung vorhanden ist (oder beide Endlagenzeiten bereits
                    // ueberschritten wurden), bleibt nur die zeitlich naehere Schaetzung.
                    $direction=$errUp<=$errDown?'up':'down';
                    $reason=(!$upPossible && !$downPossible)
                        ? 'beide Endlagenzeiten ueberschritten, zeitlich naeher'
                        : 'beide moeglich, keine letzte Richtung, zeitlich naeher';
                }

                $this->SendDebug(
                    'ROLLO MATCH',
                    'ch'.$channel.' extern | '.$elapsed.'ms | upMax~'.($expectUp+$tolUp).'ms | downMax~'.($expectDown+$tolDown).'ms -> '.$direction.' | '.$reason,
                    0
                );
            }

            // Hat eine externe Fahrt von der bekannten Startposition lange genug
            // gedauert, um den Anschlag in der erkannten Richtung zu erreichen,
            // ist der Motor dort physisch stehen geblieben. Dann exakt 0/100
            // setzen und nicht rechnerisch in die Gegenrichtung "weiterfahren".
            $endStopReached=false;
            if (($forcedEndStop??null)!==null) {
                $newPosition=(int)$forcedEndStop;
                $endStopReached=true;
                // Den anhand der Fahrzeit sicher erreichten Anschlag auch
                // wirklich in die IP-Symcon-Positionsvariable schreiben.
                $this->SetMotorPosition($channel,$newPosition);
                if ($type==='shutter') {
                    $this->SetValueIfChanged('Ch'.$channel.'Lamella',$direction==='up'?100:0);
                }
                $this->SendDebug(
                    'ROLLO ANSCHLAG SET',
                    'ch'.$channel.' Variable gesetzt -> Position='.$newPosition.'%',
                    0
                );
            } elseif (!array_key_exists('commandDirection',$m)) {
                $endTolUp=max(1000,(int)round($expectUp*0.10));
                $endTolDown=max(1000,(int)round($expectDown*0.10));
                if ($direction==='up' && $expectUp>0 && abs($elapsed-$expectUp) <= $endTolUp) {
                    $newPosition=0;
                    $endStopReached=true;
                } elseif ($direction==='down' && $expectDown>0 && abs($elapsed-$expectDown) <= $endTolDown) {
                    $newPosition=100;
                    $endStopReached=true;
                }
                if ($endStopReached) {
                    $this->SetMotorPosition($channel,$newPosition);
                    if ($type==='shutter') {
                        $this->SetValueIfChanged('Ch'.$channel.'Lamella',$direction==='up'?100:0);
                    }
                    $this->SendDebug(
                        'ROLLO ANSCHLAG',
                        'ch'.$channel.' '.$elapsed.'ms | '.$direction.' | rechnerischer Anschlag erreicht -> Position='.$newPosition.'%',
                        0
                    );
                }
            }
            if ($endStopReached ?? false) {
                // Position wurde oben bereits exakt auf den erreichten Anschlag gesetzt.
            } elseif ($type==='shutter' && $endPositionForcesTravel && $elapsed<$lamellaTime) {
                $newPosition=$position;
                $fraction=max(0.0,min(1.0,$elapsed/max(1,$lamellaTime)));
                $newLamella=$direction==='up'
                    ? max(0,min(100,(int)round(100*$fraction)))
                    : max(0,min(100,(int)round(100-(100*$fraction))));
                $this->SetValueIfChanged('Ch'.$channel.'Lamella',$newLamella);
                $this->SendDebug('LAMELLE ENDSLAGE','ch'.$channel.' '.$elapsed.'ms / '.$lamellaTime.'ms | Richtung='.$direction.' | Drehgrad='.$newLamella.'% | Position bleibt '.$position.'%',0);
            } else {
                if ($direction==='up') {
                    $newPosition=max(0,$position-(int)round($elapsed*100/max(1,$up)));
                    if ($elapsed >= $expectUp-max(750,(int)round($expectUp*0.08))) $newPosition=0;
                } else {
                    $newPosition=min(100,$position+(int)round($elapsed*100/max(1,$down)));
                    if ($elapsed >= $expectDown-max(750,(int)round($expectDown*0.08))) $newPosition=100;
                }
                $this->SetMotorPosition($channel,$newPosition);
                if ($type==='shutter') $this->SetValueIfChanged('Ch'.$channel.'Lamella',$direction==='up'?100:0);
            }
            $m['lastDirection']=$direction;
        }
        $m['moving']=false; $m['direction']=''; $m['lastDirection']=$direction;
        unset($m['commandDirection'],$m['commandTarget'],$m['commandStartPosition']);
        $state[$key]=$m; $this->WriteMotorState($state);
        $this->SendDebug('ROLLO','ch'.$channel.' ENDE | '.$elapsed.'ms | Richtung='.$direction.' | Position='.$newPosition.'%',0);
    }

    private function MotorLearnedTimeCaption(int $channel): string
    {
        $t=$this->ReadLearnedMotorTimes()[(string)$channel]??[];
        $up=(int)($t['up']??0); $down=(int)($t['down']??0);
        return ($up>0&&$down>0)
            ? 'Gelernte Fahrzeiten: HOCH '.number_format($up/1000,3,'.','').' s | RUNTER '.number_format($down/1000,3,'.','').' s'
            : 'Gelernte Fahrzeiten: noch nicht eingelernt';
    }
    public function OwnMotorTick(): void
    {
        $lock = 'ZEPA_Motion_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 0)) {
            return;
        }
        try {
            $this->OwnMotorTickLocked();
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function OwnMotorTickLocked(): void
    {
        $all=$this->ReadOwnMotorStates();
        $now=(int)round(microtime(true)*1000);
        foreach (array_keys($all) as $k) {
            $v=$all[$k]??null;
            if (!is_array($v)) { unset($all[$k]); continue; }
            if ((bool)($v['stopFailed'] ?? false) || $now<=(int)($v['until']??0)) continue;

            $channel=(int)$k;

            // Zwischenposition wie die originale zeptrionAIR-App beenden:
            // runter = off ... on, rauf = on ... off.
            if (in_array(($v['type']??''), ['position', 'lamella'], true) && isset($v['stopCommand'])) {
                $stopCommand=(string)$v['stopCommand'];
                $stateType=(string)($v['type']??'');
                // Keep the stop pending until transmission succeeds. Retry with the
                // idempotent API stop command: a timed-out on/off may already have arrived.
                if (!$this->TransmitCommand($channel, $stopCommand)) {
                    $v['stopAttempts'] = (int)($v['stopAttempts'] ?? 0) + 1;
                    $v['stopCommand'] = 'stop';
                    $v['until'] = (int)round(microtime(true)*1000) + 1000;
                    if ($v['stopAttempts'] >= 3) {
                        $v['stopFailed'] = true;
                        $this->SetStatus(202);
                        $this->LogMessage('Motorstopp für Kanal ' . $channel . ' fehlgeschlagen; Position unbestätigt. Bitte Stopp erneut ausführen.', KL_ERROR);
                    }
                    $all[$k] = $v;
                    continue;
                }
                unset($v['stopCommand'], $v['stopAttempts']);
                $this->SendDebug($stateType === 'lamella' ? 'LAMELLE STOP' : 'ROLLO STOP', 'ch' . $channel . ' Stopp übertragen', 0);
            }
            if (($v['type']??'')==='position'
                && !array_key_exists('pendingLamella',$v)
                && !isset($v['stopCommand'])
                && in_array((int)($v['target']??-1), [0,100], true)
                && strtolower($this->ReadPropertyString('Channel'.$channel.'Type'))==='shutter') {
                $finalLamella=(int)$v['target']===100?0:100;
                $this->SetValueIfChanged('Ch'.$channel.'Lamella',$finalLamella);
                $this->SendDebug(
                    'LAMELLE ENDE',
                    'ch'.$channel.' Endlagenfahrt abgeschlossen | Lamelle='.$finalLamella.'%',
                    0
                );
            }

            if (($v['type']??'')==='position' && array_key_exists('pendingLamella',$v)) {
                // Positionsfahrt ist beendet. Gepufferte Blende NICHT sofort
                // senden, sondern dem Aktor 500 ms zum Stillstand geben.
                $target=max(0,min(100,(int)$v['pendingLamella']));
                $current=($v['direction']??'down')==='down'?0:100;
                $all[$k]=[
                    'type'=>'pendingLamellaDelay',
                    'pendingCommand' => $v['pendingCommand'] ?? null,
                    'until'=>(int)round(microtime(true)*1000)+500,
                    'target'=>$target,
                    'startLamella'=>$current
                ];
                $this->SendDebug('LAMELLE PUFFER','ch'.$channel.' Positionsfahrt beendet | 500ms Wartezeit vor Blende '.$target.'%',0);
                continue;
            }
            if (($v['type']??'')==='pendingLamellaDelay') {
                $target=max(0,min(100,(int)($v['target']??0)));
                $current=max(0,min(100,(int)($v['startLamella']??0)));
                unset($all[$k]);
                $this->WriteOwnMotorStates($all);
                $this->SendDebug('LAMELLE PUFFER','ch'.$channel.' Wartezeit beendet | Blende '.$current.'% -> '.$target.'%',0);
                if ($this->StartOwnLamellaMove($channel,$target,$current) && isset($v['pendingCommand'])) {
                    $this->SyncMotorCommandStatus($channel, (int)$v['pendingCommand']);
                }
                $all=$this->ReadOwnMotorStates();
                continue;
            }
            unset($all[$k]);
        }
        $this->WriteOwnMotorStates($all);
        $pending = array_filter($all, static fn(array $state): bool => !(bool)($state['stopFailed'] ?? false));
        if ($pending === []) $this->SetTimerInterval('OwnMotorTimer', 0);
    }
    private function ReadOwnMotorStates(): array
    {
        $d=json_decode($this->ReadAttributeString('OwnMotorState'),true);
        return is_array($d)?$d:[];
    }
    private function WriteOwnMotorStates(array $d): void
    {
        $this->WriteAttributeString('OwnMotorState',json_encode($d,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    }
    private function GetOwnMotorState(int $channel): array
    {
        $all=$this->ReadOwnMotorStates(); $v=$all[(string)$channel]??[];
        if (!is_array($v)) return [];
        $v['active']=true; return $v;
    }
    private function SetOwnMotorState(int $channel,array $v): void
    {
        $all=$this->ReadOwnMotorStates(); $all[(string)$channel]=$v;
        $this->WriteOwnMotorStates($all); $this->SetTimerInterval('OwnMotorTimer',100);
    }
    private function ClearOwnMotorState(int $channel): void
    {
        $all=$this->ReadOwnMotorStates(); unset($all[(string)$channel]); $this->WriteOwnMotorStates($all);
    }

    private function StartCommandEndPositionMove(int $channel, int $target): bool
    {
        $target = $target <= 0 ? 0 : 100;
        $nowMs = (int)round(microtime(true) * 1000);
        $own = $this->GetOwnMotorState($channel);
        if (($own['type'] ?? '') === 'position' && $nowMs <= (int)($own['until'] ?? 0)) {
            $current = $this->EstimateOwnPhysicalPosition($channel, $own, $nowMs);
        } else {
            $current = $this->GetMotorPosition($channel);
        }
        $current = max(0, min(100, $current));

        // Ein expliziter Hoch-/Tief-Befehl aus der Bedienungsvariable muss
        // IMMER an den Aktor gesendet werden. Die intern bekannte Position darf
        // den Befehl nicht unterdrücken, da sie von der realen Position abweichen kann.
        $direction = $target === 100 ? 'down' : 'up';
        $command = $target === 0 ? 'on' : 'off';
        $duration = $direction === 'down'
            ? (int)round((100 - $current) * $this->EffectiveMotorTime($channel, 'down') / 100)
            : (int)round($current * $this->EffectiveMotorTime($channel, 'up') / 100);
        // Endlagenbefehle laufen bis zum Anschlag; derselbe Sicherheitsaufschlag
        // wie bei einer 0/100-%-Fahrt über die Positionsvariable.
        $duration = max(500, $duration) + 1500;

        if (!$this->SendUserCommand($channel, $command)) return false;

        $this->SetMotorPosition($channel, $target);
        // Die Lamellenanzeige nicht schon beim Fahrstart auf 0/100 springen lassen.
        // Der Endwert wird erst nach Ablauf der eigenen Endlagenfahrt gesetzt.
        $this->SetOwnMotorState($channel, [
            'type' => 'position',
            'startMs' => $nowMs,
            'until' => $nowMs + $duration,
            'startPosition' => $current,
            'target' => $target,
            'direction' => $direction
        ]);
        $this->SendDebug('ROLLO BEDIENUNG', 'ch' . $channel . ' physisch~' . $current . '% -> Soll ' . $target . '% | ' . $direction . ' | ' . $duration . 'ms', 0);
        return true;
    }

    private function QueueOrStartLamella(int $channel, int $target, int $current, ?int $command = null): bool
    {
        if ($target === $current) return false;
        $own = $this->GetOwnMotorState($channel);
        if (($own['type'] ?? '') === 'position' && microtime(true) * 1000 <= ($own['until'] ?? 0)) {
            $own['pendingLamella'] = $target;
            $own['pendingCommand'] = $command;
            $this->SetOwnMotorState($channel, $own);
            $this->CancelSceneReference($channel);
            return true;
        }
        if (!$this->StartOwnLamellaMove($channel, $target, $current)) return false;
        if ($command !== null) $this->SyncMotorCommandStatus($channel, $command);
        return true;
    }

    private function StartOwnLamellaMove(int $channel,int $target,int $current): bool
    {
        $target=max(0,min(100,$target));
        $current=max(0,min(100,$current));
        if ($target===$current) {
            return false;
        }
        $fullTime=max(100,min(32000,$this->ReadPropertyInteger('Channel'.$channel.'LamellaTimeMs')));
        $calculatedTime=max(1,(int)round(abs($target-$current)*$fullTime/100));
        // Die Lamellen-Fahrzeit wird ausschliesslich proportional aus der
        // konfigurierten Lamellenzeit berechnet. Die separate 500-ms-Pause
        // gilt nur nach einer gepufferten Positionsfahrt.
        $time=max(100,min(32000,$calculatedTime));
        $direction=$target>$current?'up':'down';
        // Wie bei der originalen zeptrionAIR-Bedienung:
        // rauf = on ... off, runter = off ... on.
        $command=$direction==='up'?'on':'off';
        $stopCommand=$direction==='up'?'off':'on';
        $this->SendDebug(
            'LAMELLE EXEC',
            'ch'.$channel.' Puffer/Variablenbefehl '.$current.'% -> '.$target.'% | berechnet='.$calculatedTime.'ms | Start='.$command.' | Stop='.$stopCommand.' nach '.$time.'ms',
            0
        );
        if ($this->SendUserCommand($channel,$command)) {
            $now=(int)round(microtime(true)*1000);
            $this->SetOwnMotorState($channel,[
                'type'=>'lamella','startMs'=>$now,'until'=>$now+$time,
                'target'=>$target,'direction'=>$direction,'stopCommand'=>$stopCommand
            ]);
            $this->SetValueIfChanged('Ch'.$channel.'Lamella',$target);
            $this->SendDebug('LAMELLE SOLL','ch'.$channel.' '.$current.'% -> '.$target.'% | '.$direction.' | '.$time.'ms',0);
            return true;
        }
        return false;
    }

    private function EstimateOwnPhysicalPosition(int $channel,array $own,int $nowMs): int
    {
        $start=max(0,min(100,(int)($own['startPosition']??0)));
        $elapsed=max(0,$nowMs-(int)($own['startMs']??$nowMs));
        $direction=(string)($own['direction']??'');
        if ($direction==='down') {
            return min(100,$start+(int)round($elapsed*100/max(1,$this->EffectiveMotorTime($channel,'down'))));
        }
        if ($direction==='up') {
            return max(0,$start-(int)round($elapsed*100/max(1,$this->EffectiveMotorTime($channel,'up'))));
        }
        return $start;
    }

    private function ReadMotorState(): array
    {
        $d=json_decode($this->ReadAttributeString('MotorRuntimeState'),true);
        return is_array($d)?$d:[];
    }
    private function WriteMotorState(array $state): void
    {
        $this->WriteAttributeString('MotorRuntimeState',json_encode($state,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    }
    private function ReadLearnedMotorTimes(): array
    {
        $d=json_decode($this->ReadAttributeString('MotorLearnedTimes'),true);
        return is_array($d)?$d:[];
    }

    private function EffectiveMotorTime(int $channel,string $direction): int
    {
        $times=$this->ReadLearnedMotorTimes();
        $learned=(int)($times[(string)$channel][$direction]??0);
        if ($learned>0) return $learned;
        return max(100,$this->ReadPropertyInteger('Channel'.$channel.($direction==='up'?'UpTimeMs':'DownTimeMs')));
    }
    private function GetMotorPosition(int $channel): int
    {
        $id=$this->FindManagedVariableID('Ch'.$channel.'Position');
        return $id>0?max(0,min(100,(int)GetValue($id))):0;
    }
    private function SetMotorPosition(int $channel,int $position): void
    {
        $this->SetValueIfChanged('Ch'.$channel.'Position',max(0,min(100,$position)));
        if (strtolower($this->ReadPropertyString('Channel'.$channel.'Type'))==='shutter') {
            if ($position===0) $this->SetValueIfChanged('Ch'.$channel.'Lamella',100);
            elseif ($position===100) $this->SetValueIfChanged('Ch'.$channel.'Lamella',0);
        }
    }

    private function ApplyChannelStates(array $data, string $source): void
    {
        $max = max(1, min(4, $this->ReadPropertyInteger('Channels')));
        for ($channel = 1; $channel <= $max; $channel++) {
            $state = $this->ExtractChannelState($data, $channel);
            if ($state === null) {
                continue;
            }
            $type = strtolower($this->ReadPropertyString('Channel' . $channel . 'Type'));
            // Rohwert aus /zrap/chscan für jeden vorhandenen Kanal als Istwert.
            $rawValue = $this->FindNumericValue($state, ['val', 'value', 'state']);
            if ($rawValue !== null && $this->ReadPropertyBoolean('ShowChannelActualValues')) {
                $rawIdent = 'Ch' . $channel . 'ActualValue';
                $this->SetValueIfChanged($rawIdent, $rawValue);
            }
            if ($rawValue !== null && $rawValue < 0) continue;
            // Für den DALI-Test den gelieferten Rohwert separat sichtbar machen.
            if ($type === 'dimmer') {
                $this->SendDebug(
                    'Dimmer Status',
                    $source . ' / ch' . $channel . ' => ' .
                    json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    0
                );
            }
            if ($type === 'light') {
                $ident = 'Ch' . $channel . 'Switch';
                $variableID = @$this->GetIDForIdent($ident);
                if ($variableID > 0) {
                    $value = $this->StateToBool($state);
                    if ($value !== null && GetValue($variableID) !== $value) {
                        $this->SetValue($ident, $value);
                    }
                }
            } elseif ($type === 'dimmer' && $rawValue !== null) {
                $rawPercent = max(0, min(100, (int)round($rawValue)));
                $this->SendDebug(
                    'Dimmer Rohwert',
                    'ch' . $channel . ' / ' . $source . ' / val=' . $rawPercent .
                    ' (0=Aus, 100=Ein; kein Dimmwert)',
                    0
                );
                // chscan liefert beim Dimmer nur den Schaltzustand.
                // Deshalb aktualisieren wir ausschließlich Ein/Aus. Die zuletzt
                // gewählte Dimmstufe bleibt auch bei 0=Aus unverändert erhalten.
                if ($rawPercent === 0) {
                    $this->SetValueIfChanged('Ch' . $channel . 'DimmerSwitch', false);
                } elseif ($rawPercent === 100) {
                    $this->SetValueIfChanged('Ch' . $channel . 'DimmerSwitch', true);
                }
            }
        }
    }
    private function ExtractChannelState(array $data, int $channel): mixed
    {
        $key = 'ch' . $channel;
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entryChannel = (string)($entry['ch'] ?? $entry['channel'] ?? $entry['id'] ?? '');
            if ($entryChannel === (string)$channel || strtolower($entryChannel) === $key) {
                return $entry;
            }
        }
        return null;
    }
    private function StateToBool(mixed $state): ?bool
    {
        if (is_array($state)) {
            foreach (['val', 'value', 'state'] as $key) {
                if (array_key_exists($key, $state)) {
                    return $this->StateToBool($state[$key]);
                }
            }
            return null;
        }
        if (is_bool($state)) {
            return $state;
        }
        $value = strtolower(trim((string)$state));
        if (in_array($value, ['1', 'true', 'on'], true)) {
            return true;
        }
        if (in_array($value, ['0', 'false', 'off'], true)) {
            return false;
        }
        if (is_numeric($state)) {
            return (float)$state < 0 ? null : (float)$state > 0;
        }
        return null;
    }
    private function FindNumericValue(mixed $data, array $preferredKeys): ?float
    {
        if (is_numeric($data)) {
            return (float)$data;
        }
        if (!is_array($data)) {
            return null;
        }
        foreach ($preferredKeys as $key) {
            if (array_key_exists($key, $data) && is_numeric($data[$key])) {
                return (float)$data[$key];
            }
        }
        foreach ($data as $value) {
            $found = $this->FindNumericValue($value, $preferredKeys);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }
    private function SetValueIfChanged(string $ident, mixed $value): void
    {
        $variableID = $this->FindManagedVariableID($ident);
        if ($variableID > 0 && GetValue($variableID) !== $value) {
            // RegisterVariable-Statusvariablen wurden für die gemeinsame
            // Jalousie-Darstellung unter die Dummy-Instanz verschoben.
            // SetValue($ident, ...) sucht nur direkt unter der Modulinstanz und
            // findet sie dort nicht mehr. Daher den Modul-internen Wert direkt
            // über die Variablen-ID aktualisieren.
            $this->SetValueByID($variableID, $value);
        }
    }
    private function SetValueByID(int $variableID, mixed $value): void
    {
        // IPS_RequestAction would trigger the actuator again. We only need to
        // update the calculated status here. Temporarily move the registered
        // variable back to its owning module, let IPSModule::SetValue update it,
        // and restore the Dummy parent immediately afterwards.
        $object = IPS_GetObject($variableID);
        $parentID = (int)$object['ParentID'];
        $ident = (string)$object['ObjectIdent'];
        if ($parentID === $this->InstanceID) {
            $this->SetValue($ident, $value);
            return;
        }
        IPS_SetParent($variableID, $this->InstanceID);
        try {
            $this->SetValue($ident, $value);
        } finally {
            IPS_SetParent($variableID, $parentID);
        }
    }
    private function FindManagedVariableID(string $ident): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id !== false && IPS_VariableExists($id)) {
            return $id;
        }
        // Statusvariablen für zusammengefasste Darstellungen können unter einer
        // Dummy-Instanz liegen. Alle direkten Child-Instanzen durchsuchen, damit
        // Dimmer und Rollo unabhängig vom Parent zuverlässig gefunden werden.
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $childID) {
            if (!IPS_InstanceExists($childID)) {
                continue;
            }
            $id = @IPS_GetObjectIDByIdent($ident, $childID);
            if ($id !== false && IPS_VariableExists($id)) {
                return $id;
            }
        }
        return 0;
    }
    private function EnsureDimmerDummy(int $channel, string $name): int
    {
        $ident = 'Ch' . $channel . 'Dimmer';
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id === false || !IPS_InstanceExists($id)) {
            $id = IPS_CreateInstance('{485D0419-BE97-4548-AA9C-C083EB82E61E}');
            IPS_SetParent($id, $this->InstanceID);
            IPS_SetIdent($id, $ident);
            IPS_ApplyChanges($id);
        }
        IPS_SetName($id, $name);
        IPS_SetPosition($id, $channel * 10);
        return $id;
    }
    private function EnsureDimmerVariable(int $dummyID, string $ident, string $name, int $type, array $presentation, int $position): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $dummyID);
        if ($id === false || !IPS_VariableExists($id)) {
            // Bestehende Modulvariable (auch aus einem manuell angelegten Dummy)
            // übernehmen, damit beim Update keine zweite Variable entsteht.
            $existingID = $this->FindManagedVariableID($ident);
            if ($existingID > 0) {
                $id = $existingID;
            } else {
                if ($type === VARIABLETYPE_BOOLEAN) {
                    $this->RegisterVariableBoolean($ident, $name, '', $position);
                } else {
                    $this->RegisterVariableInteger($ident, $name, '', $position);
                }
                $this->EnableAction($ident);
                $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            }
            if ($id !== false && IPS_VariableExists($id)) {
                IPS_SetParent($id, $dummyID);
            }
        }
        if ($id === false || !IPS_VariableExists($id)) {
            throw new Exception('Dimmer-Variable konnte nicht angelegt werden: ' . $ident);
        }
        IPS_SetName($id, $name);
        IPS_SetPosition($id, $position);
        IPS_SetVariableCustomPresentation($id, $presentation);
        return $id;
    }
    private function RemoveDimmerDummy(int $channel): void
    {
        $id = @IPS_GetObjectIDByIdent('Ch' . $channel . 'Dimmer', $this->InstanceID);
        if ($id === false || !IPS_InstanceExists($id)) {
            return;
        }
        foreach (IPS_GetChildrenIDs($id) as $childID) {
            if (!IPS_VariableExists($childID)) {
                continue;
            }
            $object = IPS_GetObject($childID);
            $ident = (string)($object['ObjectIdent'] ?? '');
            if ($ident !== '') {
                // Modulvariablen ausschließlich über die Modul-API entfernen.
                $this->UnregisterVariable($ident);
            }
        }
        IPS_DeleteInstance($id);
    }
    private function EnsureShutterDummy(int $channel, string $name): int
    {
        $ident = 'Ch' . $channel . 'Shutter';
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id === false || !IPS_InstanceExists($id)) {
            $id = IPS_CreateInstance('{485D0419-BE97-4548-AA9C-C083EB82E61E}');
            IPS_SetParent($id, $this->InstanceID);
            IPS_SetIdent($id, $ident);
            IPS_ApplyChanges($id);
        }
        IPS_SetName($id, $name);
        IPS_SetPosition($id, $channel * 10);
        return $id;
    }
    private function EnsureShutterVariable(int $dummyID, string $ident, string $name, array $presentation, int $position): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $dummyID);
        if ($id === false || !IPS_VariableExists($id)) {
            // Die Variable zuerst als echte Modulvariable registrieren und mit
            // EnableAction() an RequestAction() anbinden. Keine CustomAction.
            $oldID = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            if ($oldID !== false && IPS_VariableExists($oldID)) {
                $id = $oldID;
                $this->EnableAction($ident);
            } else {
                $this->RegisterVariableInteger($ident, $name, '', $position);
                $this->EnableAction($ident);
                $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            }
            if ($id !== false && IPS_VariableExists($id)) {
                IPS_SetParent($id, $dummyID);
            }
        }
        if ($id === false || !IPS_VariableExists($id)) {
            throw new Exception('Rollo-Variable konnte nicht angelegt werden: ' . $ident);
        }
        IPS_SetName($id, $name);
        IPS_SetPosition($id, $position);
        IPS_SetVariableCustomPresentation($id, $presentation);
        return $id;
    }
    private function RemoveShutterDummy(int $channel): void
    {
        $id = @IPS_GetObjectIDByIdent('Ch' . $channel . 'Shutter', $this->InstanceID);
        if ($id === false || !IPS_InstanceExists($id)) {
            return;
        }
        foreach (IPS_GetChildrenIDs($id) as $childID) {
            if (!IPS_VariableExists($childID)) {
                continue;
            }
            $object = IPS_GetObject($childID);
            $ident = (string)($object['ObjectIdent'] ?? '');
            if ($ident !== '') {
                // Modulvariablen ausschließlich über die Modul-API entfernen.
                $this->UnregisterVariable($ident);
            }
        }
        IPS_DeleteInstance($id);
    }
    private function SetVariableName(string $ident, string $name): void
    {
        $variableID = @$this->GetIDForIdent($ident);
        if ($variableID > 0 && IPS_GetName($variableID) !== $name) {
            IPS_SetName($variableID, $name);
        }
    }
    private function ApplyInfoVariables(): void
    {
        $variables = [
            ['ShowOnline', 'Online', VARIABLETYPE_BOOLEAN, 'Erreichbar', ['PRESENTATION' => VARIABLE_PRESENTATION_SWITCH], 1000],
            ['ShowIPAddress', 'IPAddress', VARIABLETYPE_STRING, 'IP-Adresse', ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION], 1010],
            ['ShowDeviceTypeInfo', 'DeviceTypeInfo', VARIABLETYPE_STRING, 'Gerätetyp', ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION], 1020],
            ['ShowSerialNumberInfo', 'SerialNumberInfo', VARIABLETYPE_STRING, 'Seriennummer', ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION], 1030],
            ['ShowSoftwareInfo', 'SoftwareInfo', VARIABLETYPE_STRING, 'Software / Firmware', ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION], 1040],
            ['ShowRSSI', 'RSSI', VARIABLETYPE_INTEGER, 'WLAN RSSI', ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'SUFFIX' => ' dBm'], 1050]
        ];
        foreach ($variables as [$property, $ident, $type, $name, $presentation, $position]) {
            if (!$this->ReadPropertyBoolean($property)) {
                $id = @$this->GetIDForIdent($ident);
                if ($id > 0) {
                    $this->UnregisterVariable($ident);
                }
                continue;
            }
            if ($type === VARIABLETYPE_BOOLEAN) {
                $this->RegisterVariableBoolean($ident, $name, $presentation, $position);
            } elseif ($type === VARIABLETYPE_INTEGER) {
                $this->RegisterVariableInteger($ident, $name, $presentation, $position);
            } else {
                $this->RegisterVariableString($ident, $name, $presentation, $position);
            }
        }
        for ($channel = 1; $channel <= 4; $channel++) {
            $ident = 'Ch' . $channel . 'ActualValue';
            $enabled = $this->ReadPropertyBoolean('ShowChannelActualValues')
                && $channel <= max(1, min(4, $this->ReadPropertyInteger('Channels')))
                && strtolower($this->ReadPropertyString('Channel' . $channel . 'Type')) !== 'unused';
            if ($enabled) {
                $name = trim($this->ReadPropertyString('Channel' . $channel . 'Name'));
                $this->RegisterVariableFloat($ident, ($name !== '' ? $name : 'Kanal ' . $channel) . ' Istwert', ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION], $channel * 10 + 8);
            } else {
                $id = @$this->GetIDForIdent($ident);
                if ($id > 0) {
                    $this->UnregisterVariable($ident);
                }
            }
        }
    }
    private function ApplyChannelVariables(): void
    {
        $max = max(1, min(4, $this->ReadPropertyInteger('Channels')));
        for ($channel = 1; $channel <= 4; $channel++) {
            $type = strtolower($this->ReadPropertyString('Channel' . $channel . 'Type'));
            if (!in_array($type, self::CHANNEL_TYPES, true)) {
                $type = 'unused';
            }
            $name = trim($this->ReadPropertyString('Channel' . $channel . 'Name'));
            if ($name === '') {
                $name = 'Kanal ' . $channel;
            }
            $active = $channel <= $max && $type !== 'unused';
            if ($active && $type === 'light') {
                $ident = 'Ch' . $channel . 'Switch';
                $this->RegisterVariableBoolean($ident, $name, ['PRESENTATION' => VARIABLE_PRESENTATION_SWITCH], $channel * 10);
                $this->SetVariableName($ident, $name);
                $this->EnableAction($ident);
            } elseif ($active && $type === 'dimmer') {
                // Für die native Symcon-Lichtdarstellung müssen Status und
                // Intensität gemeinsam unter einer Instanz liegen.
                $dummyID = $this->EnsureDimmerDummy($channel, $name);
                $switchIdent = 'Ch' . $channel . 'DimmerSwitch';
                $this->EnsureDimmerVariable($dummyID, $switchIdent, $name, VARIABLETYPE_BOOLEAN, [
                    'PRESENTATION' => VARIABLE_PRESENTATION_SWITCH,
                    'USAGE_TYPE' => 0
                ], 10);
                $ident = 'Ch' . $channel . 'Level';
                $this->EnsureDimmerVariable($dummyID, $ident, $name . ' Helligkeit', VARIABLETYPE_INTEGER, [
                    'PRESENTATION' => VARIABLE_PRESENTATION_SLIDER,
                    'MIN' => 0,
                    'MAX' => 100,
                    'STEP_SIZE' => 10,
                    'USAGE_TYPE' => 2,
                    'PERCENTAGE' => false,
                    'SUFFIX' => ' %'
                ], 20);
                // Separate Bedienungsvariable für externe Taster/Ablaufpläne:
                // Heller startet dim_up, Stopp beendet die Fahrt, Dunkler startet dim_down.
                $commandIdent = 'Ch' . $channel . 'Command';
                $commandOptions = [
                    ['Value' => 0, 'Caption' => 'Heller',  'IconActive' => false, 'IconValue' => '', 'Color' => -1],
                    ['Value' => 2, 'Caption' => 'Stopp',   'IconActive' => false, 'IconValue' => '', 'Color' => -1],
                    ['Value' => 4, 'Caption' => 'Dunkler', 'IconActive' => false, 'IconValue' => '', 'Color' => -1]
                ];
                for ($scene = 1; $scene <= 4; $scene++) {
                    if (!$this->ReadPropertyBoolean('Channel' . $channel . 'Scene' . $scene . 'Visible')) {
                        continue;
                    }
                    $caption = trim($this->ReadPropertyString('Channel' . $channel . 'Scene' . $scene . 'Name'));
                    $commandOptions[] = [
                        'Value' => 10 + $scene,
                        'Caption' => $caption !== '' ? $caption : 'Szene ' . $scene,
                        'IconActive' => false, 'IconValue' => '', 'Color' => -1
                    ];
                }
                $commandPresentation = [
                    'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
                    'LAYOUT' => 1,
                    'DISPLAY' => 0,
                    'OPTIONS' => json_encode($commandOptions, JSON_UNESCAPED_UNICODE)
                ];
                // Bedienung wie bei Rollo/Markise direkt unter der Modulinstanz.
                // Bestehende Variable nur verschieben, niemals löschen/neuanlegen.
                $existingCommandID = $this->FindManagedVariableID($commandIdent);
                if ($existingCommandID > 0 && IPS_VariableExists($existingCommandID)) {
                    IPS_SetParent($existingCommandID, $this->InstanceID);
                } else {
                    $this->RegisterVariableInteger($commandIdent, $name . ' Bedienung', $commandPresentation, $channel * 10 + 2);
                }
                $this->SetVariableName($commandIdent, $name . ' Bedienung');
                $this->EnableAction($commandIdent);
                $commandID = @$this->GetIDForIdent($commandIdent);
                if ($commandID > 0 && IPS_VariableExists($commandID)) {
                    IPS_SetPosition($commandID, $channel * 10 + 2);
                    IPS_SetVariableCustomPresentation($commandID, $commandPresentation);
                }
            } elseif ($active && $type === 'awning') {
                // Markise: Position plus Bedienung wie beim Rollo, jedoch ohne Lamellen.
                $this->RemoveShutterDummy($channel);
                $positionIdent = 'Ch' . $channel . 'Position';
                $this->RegisterVariableInteger($positionIdent, $name, [
                    'PRESENTATION' => VARIABLE_PRESENTATION_SHUTTER,
                    'USAGE_TYPE' => 0,
                    'OPEN_OUTSIDE_VALUE' => 0,
                    'CLOSE_INSIDE_VALUE' => 100,
                    'SUN_POSITION' => 1
                ], $channel * 10);
                $this->SetVariableName($positionIdent, $name);
                $this->EnableAction($positionIdent);

                $commandOptions = [
                    ['Value' => 0, 'Caption' => 'Hoch',  'IconActive' => false, 'IconValue' => '', 'Color' => -1],
                    ['Value' => 2, 'Caption' => 'Stopp', 'IconActive' => false, 'IconValue' => '', 'Color' => -1],
                    ['Value' => 4, 'Caption' => 'Tief',  'IconActive' => false, 'IconValue' => '', 'Color' => -1]
                ];
                for ($scene = 1; $scene <= 4; $scene++) {
                    if (!$this->ReadPropertyBoolean('Channel' . $channel . 'Scene' . $scene . 'Visible')) continue;
                    $caption = trim($this->ReadPropertyString('Channel' . $channel . 'Scene' . $scene . 'Name'));
                    $commandOptions[] = [
                        'Value' => 10 + $scene,
                        'Caption' => $caption !== '' ? $caption : 'Szene ' . $scene,
                        'IconActive' => false, 'IconValue' => '', 'Color' => -1
                    ];
                }
                $commandIdent = 'Ch' . $channel . 'Command';
                $commandPresentation = [
                    'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
                    'LAYOUT' => 1,
                    'DISPLAY' => 0,
                    'OPTIONS' => json_encode($commandOptions, JSON_UNESCAPED_UNICODE)
                ];
                $this->RegisterVariableInteger($commandIdent, $name . ' Bedienung', $commandPresentation, $channel * 10 + 2);
                $this->SetVariableName($commandIdent, $name . ' Bedienung');
                $this->EnableAction($commandIdent);
                // RegisterVariableInteger() aktualisiert bei einer bereits vorhandenen
                // Modulvariable die CustomPresentation nicht in jedem Fall. Die
                // Enumeration deshalb nach ApplyChanges explizit neu setzen, damit
                // neu aktivierte/umbenannte S1-S4 sofort in "Bedienung" erscheinen.
                $commandID = @$this->GetIDForIdent($commandIdent);
                if ($commandID > 0 && IPS_VariableExists($commandID)) {
                    IPS_SetVariableCustomPresentation($commandID, $commandPresentation);
                }
            } elseif ($active && $type === 'shutter') {
                $dummyID = $this->EnsureShutterDummy($channel, $name);
                $positionIdent = 'Ch' . $channel . 'Position';
                $this->EnsureShutterVariable($dummyID, $positionIdent, 'Position', [
                    'PRESENTATION' => VARIABLE_PRESENTATION_SHUTTER,
                    'USAGE_TYPE' => 0,
                    'OPEN_OUTSIDE_VALUE' => 0,
                    'CLOSE_INSIDE_VALUE' => 100,
                    'SUN_POSITION' => 1
                ], 10);
                $lamellaIdent = 'Ch' . $channel . 'Lamella';
                $this->EnsureShutterVariable($dummyID, $lamellaIdent, 'Drehgrad', [
                    'PRESENTATION' => VARIABLE_PRESENTATION_SHUTTER,
                    'USAGE_TYPE' => 1,
                    'CLOSE_INSIDE_VALUE' => 0,
                    'OPEN_OUTSIDE_VALUE' => 100,
                    'MAX_ROTATION_INSIDE' => 0,
                    'MAX_ROTATION_OUTSIDE' => 75,
                    'SUN_POSITION' => 1
                ], 20);

                $commandOptions = [
                    ['Value' => 0, 'Caption' => 'Hoch',         'IconActive' => false, 'IconValue' => '', 'Color' => -1],
                    ['Value' => 1, 'Caption' => 'Lamellen auf', 'IconActive' => false, 'IconValue' => '', 'Color' => -1],
                    ['Value' => 2, 'Caption' => 'Stopp',        'IconActive' => false, 'IconValue' => '', 'Color' => -1],
                    ['Value' => 3, 'Caption' => 'Lamellen zu',  'IconActive' => false, 'IconValue' => '', 'Color' => -1],
                    ['Value' => 4, 'Caption' => 'Tief',         'IconActive' => false, 'IconValue' => '', 'Color' => -1]
                ];
                for ($scene = 1; $scene <= 4; $scene++) {
                    if (!$this->ReadPropertyBoolean('Channel' . $channel . 'Scene' . $scene . 'Visible')) continue;
                    $caption = trim($this->ReadPropertyString('Channel' . $channel . 'Scene' . $scene . 'Name'));
                    $commandOptions[] = [
                        'Value' => 10 + $scene,
                        'Caption' => $caption !== '' ? $caption : 'Szene ' . $scene,
                        'IconActive' => false, 'IconValue' => '', 'Color' => -1
                    ];
                }
                $commandIdent = 'Ch' . $channel . 'Command';
                $commandPresentation = [
                    'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
                    'LAYOUT' => 1,
                    'DISPLAY' => 0,
                    'OPTIONS' => json_encode($commandOptions, JSON_UNESCAPED_UNICODE)
                ];
                $this->RegisterVariableInteger($commandIdent, $name . ' Bedienung', $commandPresentation, $channel * 10 + 2);
                $this->SetVariableName($commandIdent, $name . ' Bedienung');
                $this->EnableAction($commandIdent);
                // RegisterVariableInteger() aktualisiert bei einer bereits vorhandenen
                // Modulvariable die CustomPresentation nicht in jedem Fall. Die
                // Enumeration deshalb nach ApplyChanges explizit neu setzen, damit
                // neu aktivierte/umbenannte S1-S4 sofort in "Bedienung" erscheinen.
                $commandID = @$this->GetIDForIdent($commandIdent);
                if ($commandID > 0 && IPS_VariableExists($commandID)) {
                    IPS_SetVariableCustomPresentation($commandID, $commandPresentation);
                }
            }
            // Nicht mehr zum Kanaltyp passende alte Steuervariablen entfernen.
            foreach ([
                'Switch' => $active && $type === 'light',
                'DimmerSwitch' => $active && $type === 'dimmer',
                'Level' => $active && $type === 'dimmer',
                'Position' => $active && in_array($type, ['shutter', 'awning'], true),
                'Lamella' => $active && $type === 'shutter',
                'Command' => $active && in_array($type, ['dimmer', 'shutter', 'awning'], true)
            ] as $suffix => $needed) {
                if ($needed) {
                    continue;
                }
                $oldIdent = 'Ch' . $channel . $suffix;
                $oldID = $this->FindManagedVariableID($oldIdent);
                if ($oldID > 0 && IPS_VariableExists($oldID)) {
                    // Modulvariablen ausschließlich über UnregisterVariable() entfernen.
                    $this->UnregisterVariable($oldIdent);
                }
            }
            if (!($active && $type === 'dimmer')) {
                $this->RemoveDimmerDummy($channel);
            }
            if (!($active && $type === 'shutter')) {
                $this->RemoveShutterDummy($channel);
            }
            $showSceneVariable = false;
            for ($scene = 1; $scene <= 4; $scene++) {
                if ($this->ReadPropertyBoolean('Channel' . $channel . 'Scene' . $scene . 'Visible')) {
                    $showSceneVariable = true;
                    break;
                }
            }
            $sceneIdent = 'Ch' . $channel . 'Scene';
            if ($active && $showSceneVariable && !in_array($type, ['dimmer', 'shutter', 'awning'], true)) {
                $sceneName = $name . ' Szenen';
                $sceneOptions = [];
                for ($scene = 1; $scene <= 4; $scene++) {
                    if (!$this->ReadPropertyBoolean('Channel' . $channel . 'Scene' . $scene . 'Visible')) {
                        continue;
                    }
                    $caption = trim($this->ReadPropertyString('Channel' . $channel . 'Scene' . $scene . 'Name'));
                    $sceneOptions[] = [
                        'Value' => $scene,
                        'Caption' => $caption !== '' ? $caption : 'Szene ' . $scene,
                        // IP-Symcon 8.2 Enumeration erwartet diese Felder in jedem OPTIONS-Eintrag.
                        // Fehlen sie, wirft enumerationForm.php u.a. "Undefined array key IconActive".
                        'IconActive' => false,
                        'IconValue' => '',
                        'Color' => -1
                    ];
                }
                $this->RegisterVariableInteger($sceneIdent, $sceneName, [
                    'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
                    'LAYOUT' => 1,
                    'DISPLAY' => 0,
                    'OPTIONS' => json_encode($sceneOptions, JSON_UNESCAPED_UNICODE)
                ], $channel * 10 + 5);
                $this->SetVariableName($sceneIdent, $sceneName);
                $this->EnableAction($sceneIdent);
            } else {
                $sceneID = @$this->GetIDForIdent($sceneIdent);
                if ($sceneID > 0) {
                    $this->UnregisterVariable($sceneIdent);
                }
            }
        }
    }

    private function HasPotentialSmartButtonChannel(): bool
    {
        $maxChannels = max(1, min(4, $this->ReadPropertyInteger('Channels')));
        for ($channel = 1; $channel <= $maxChannels; $channel++) {
            if (strtolower($this->ReadPropertyString('Channel' . $channel . 'Type')) === 'unused') {
                return true;
            }
        }
        return false;
    }

    private function UpdateSmartButtonHook(): void
    {
        $hook = $this->SmartButtonHookName();
        if ($this->HasPotentialSmartButtonChannel()) {
            $this->RegisterHook($hook);
            $this->SendDebug('Smart-Taster', 'System-Hook registriert: /hook/' . $hook, 0);
            return;
        }

        $this->UnregisterHook($hook);
        $this->SendDebug('Smart-Taster', 'Kein freier Kanal – System-Hook entfernt: /hook/' . $hook, 0);
    }

    private function SmartButtonHookName(): string
    {
        return 'zeptrionair-' . $this->InstanceID;
    }

    public function GetSmartButtonCallbackData(string $sceneID): string
    {
        $sceneID = preg_replace('/[^a-zA-Z0-9_-]/', '', $sceneID) ?? '';
        if ($sceneID === '' || !$this->HasPotentialSmartButtonChannel()) {
            return json_encode(['success' => false, 'message' => 'Zielinstanz ist kein potenzieller Smart-Taster.'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $token = $this->ReadAttributeString('SmartButtonToken');
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            $this->WriteAttributeString('SmartButtonToken', $token);
        }
        return json_encode([
            'success' => true,
            'path' => '/hook/' . $this->SmartButtonHookName() . '?action=run&scene=' . rawurlencode($sceneID) . '&token=' . rawurlencode($token)
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function StoreSmartButtonSceneData(string $sceneJSON): string
    {
        try {
            $entry = json_decode($sceneJSON, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($entry) || (string)($entry['id'] ?? '') === '') {
                throw new RuntimeException('Ungültige Smart-Taster-Szene.');
            }
            $scenes = $this->ReadScenes();
            $found = false;
            foreach ($scenes as &$scene) {
                $sameID = (string)($scene['id'] ?? '') === (string)$entry['id'];

                // Nur dieselbe UI-Szene (gleiche ID) ersetzen.
                // Verschiedene physische Smart-Taster dürfen bewusst dieselbe Bezeichnung
                // und dieselben Ziele besitzen. Eine inhaltliche Duplikaterkennung würde
                // sonst beim Programmieren des zweiten Tasters die Callback-Szene des
                // ersten Tasters entfernen; dessen gespeicherter Callback zeigt dann auf
                // eine nicht mehr vorhandene Szenen-ID.
                if ($sameID) {
                    $scene = $entry;
                    $found = true;
                    break;
                }
            }
            unset($scene);
            if (!$found) {
                $scenes[] = $entry;
            }
            $this->WriteScenes($scenes);
            return json_encode(['success' => true, 'scenes' => $scenes], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            return json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
    }

    private function GetSmartButtonCallbackForInstance(int $instanceID, string $sceneID): array
    {
        if (!$this->IsDeviceInstance($instanceID)) {
            return ['success' => false, 'message' => 'Erkannte Smart-Taster-Instanz ist ungültig.'];
        }
        $raw = $instanceID === $this->InstanceID
            ? $this->GetSmartButtonCallbackData($sceneID)
            : (string)call_user_func('ZEPA_GetSmartButtonCallbackData', $instanceID, $sceneID);
        $result = json_decode($raw, true);
        return is_array($result) ? $result : ['success' => false, 'message' => 'Callback der Zielinstanz konnte nicht ermittelt werden.'];
    }

    private function StoreSmartButtonSceneForInstance(int $instanceID, array $entry): array
    {
        if (!$this->IsDeviceInstance($instanceID)) {
            return ['success' => false, 'message' => 'Erkannte Smart-Taster-Instanz ist ungültig.'];
        }
        $json = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return ['success' => false, 'message' => 'Szene konnte nicht serialisiert werden.'];
        }
        $raw = $instanceID === $this->InstanceID
            ? $this->StoreSmartButtonSceneData($json)
            : (string)call_user_func('ZEPA_StoreSmartButtonSceneData', $instanceID, $json);
        $result = json_decode($raw, true);
        return is_array($result) ? $result : ['success' => false, 'message' => 'Antwort der Zielinstanz ist ungültig.'];
    }

    private const NOTIFY_HEADER_LIMIT = 4096;
    private const NOTIFY_BODY_LIMIT = 16384;

    // Serialize socket state only. Never hold this lock during channel actions or parent reconfiguration.
    private function NotifyLocked(callable $operation): mixed
    {
        $lock = 'ZEPA_NotifyState_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 3000)) {
            $this->SendDebug('CHNOTIFY', 'Socketzustand belegt, Watchdog bleibt aktiv', 0);
            return false;
        }
        try {
            return $operation();
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function ClearNotifyRequest(): void
    {
        $this->SetBuffer('NotifyGeneration', (string)((int)$this->GetBuffer('NotifyGeneration') + 1));
        $this->SetBuffer('NotifyBuffer', '');
        $this->SetBuffer('NotifyPending', '');
        $this->SetBuffer('NotifyDeadline', '0');
    }

    private function BindNotifyParent(int $parent, string $host): void
    {
        $old = (int)$this->GetBuffer('NotifyParent');
        if ($old === $parent && $host === $this->GetBuffer('NotifyHost')
            && $this->GetBuffer('NotifyListening') === '1') return;
        if ($old > 0 && $old !== $parent && IPS_InstanceExists($old)) {
            $this->UnregisterMessage($old, IM_CHANGESTATUS);
        }
        $lost = $parent === 0 && $old > 0 && $this->GetBuffer('NotifyConnectionStatus') !== '104';
        if ($parent > 0) $this->RegisterMessage($parent, IM_CHANGESTATUS);
        $this->SetBuffer('NotifyParent', (string)$parent);
        $this->SetBuffer('NotifyHost', $host);
        $this->ClearNotifyRequest();
        $this->SetBuffer('NotifyListening', $host === '' ? '0' : '1');
        $this->SetBuffer('NotifyOnline', '0');
        $this->SetBuffer('NotifyConnectionStatus', $lost ? '202' : '104');
        if ($this->ReadPropertyBoolean('ShowOnline')) $this->SetValueIfChanged('Online', false);
        $this->SetBuffer('NotifyStart', (string)microtime(true));
        $this->SetBuffer('NotifyRetryAt', '0');
        $this->SetTimerInterval('RecoveryTimer', 0);
    }

    private function CheckNotifySocket(): void
    {
        $this->NotifyLocked(function (): void {
            if ($this->GetBuffer('NotifyListening') === '1') $this->ReconcileNotify(true);
        });
    }

    public function StartNotifyListener(): bool
    {
        return (bool)$this->NotifyLocked(function (): bool {
            return $this->ReconcileNotify(false);
        });
    }

    private function ReconcileNotify(bool $debug): bool
    {
        $host = trim($this->ReadPropertyString('Host'));
        $parent = (int)(IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        $exists = $parent > 0 && IPS_InstanceExists($parent);
        $this->BindNotifyParent($host !== '' && $exists ? $parent : 0, $host);
        if ($host === '') {
            $this->SetStatus(201);
            return false;
        }
        $configuration = $exists ? (json_decode(IPS_GetConfiguration($parent), true) ?? []) : [];
        $active = $exists && $this->HasActiveParent();
        $status = $exists ? (int)(IPS_GetInstance($parent)['InstanceStatus'] ?? 0) : 0;
        $open = (bool)($configuration['Open'] ?? true);
        if ($debug) {
            $this->SendDebug('Socketstatus', json_encode([
                'InstanzID' => $parent, 'Status' => $status, 'Host' => $configuration['Host'] ?? '',
                'Port' => (int)($configuration['Port'] ?? 0), 'Open' => $open,
                'ParentAktiv' => $active, 'Anfrage' => $this->GetBuffer('NotifyPending')
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0);
        }
        if (!$open || !$active || $status !== 102) {
            $this->WaitForSocket(!$open);
            return false;
        }
        if ($this->GetBuffer('NotifyPending') !== '') return true;
        if ($this->RetryPending() || $this->GetBuffer('NotifyResetting') === '1') return false;
        $this->SetCommunicationReady();
        return $this->SendNotifyRequest('/zrap/chscan', 'scan');
    }

    private function WaitForSocket(bool $closed): void
    {
        $now = microtime(true);
        $previous = (int)$this->GetBuffer('NotifyConnectionStatus');
        $expired = $now - (float)$this->GetBuffer('NotifyStart') >= 60;
        $failure = $expired || $previous === 102 || $previous === 202 || $this->GetBuffer('NotifyPending') !== '';
        // Open=false during our own timeout reset is not a user-requested shutdown.
        if ($this->GetBuffer('NotifyResetting') === '1') return;
        if ($closed) {
            $this->SetBuffer('NotifyStart', (string)$now);
            $this->SetBuffer('NotifyRetryAt', '0');
        }
        $this->SetTimerInterval('RecoveryTimer', 0);
        $this->SetNotifyUnavailable(!$closed && $failure ? 202 : 104);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message !== IM_CHANGESTATUS) return;
        $this->NotifyLocked(function () use ($SenderID, $Data): void {
            if ($SenderID !== (int)$this->GetBuffer('NotifyParent')
                || $this->GetBuffer('NotifyListening') !== '1') return;
            $status = (int)($Data[0] ?? 0);
            $this->SendDebug('RECOVERY', 'Client Socket ' . $SenderID . ' Status: ' . $status, 0);
            if ($this->GetBuffer('NotifyResetting') === '1') {
                $this->SetBuffer('NotifyReadyDuringReset', $status === 102 ? '1' : '0');
                return;
            }
            // Re-read the live socket so delayed events cannot undo a newer status.
            $this->ReconcileNotify(false);
        });
    }

    private function RetryPending(): bool
    {
        $remaining = (float)$this->GetBuffer('NotifyRetryAt') - microtime(true);
        if ($remaining <= 0) return false;
        if ($this->GetTimerInterval('RecoveryTimer') === 0) {
            $this->SetTimerInterval('RecoveryTimer', max(1, (int)ceil(1000 * $remaining)));
        }
        return true;
    }

    public function RecoveryTick(): void
    {
        $reset = $this->NotifyLocked(function (): int {
            if ($this->GetBuffer('NotifyListening') !== '1') {
                $this->SetTimerInterval('RecoveryTimer', 0);
                return 0;
            }
            $pending = $this->GetBuffer('NotifyPending');
            if (!$this->HasActiveParent() || $pending === '') {
                $this->ReconcileNotify(false);
                return 0;
            }
            if (microtime(true) < (float)$this->GetBuffer('NotifyDeadline')) return 0;
            if ($pending === 'processing') {
                $this->EnterNotifyRecovery('Verarbeitung abgelaufen');
                return 0;
            }
            $parent = (int)$this->GetBuffer('NotifyParent');
            if ($parent <= 0 || !IPS_InstanceExists($parent)
                || (int)(IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0) !== $parent
                || !(json_decode(IPS_GetConfiguration($parent), true)['Open'] ?? false)) {
                $this->ReconcileNotify(false);
                return 0;
            }
            $this->EnterNotifyRecovery('Antwortfrist überschritten');
            return $parent;
        });
        // Discard a timed-out stream before reusing it. Never open a disabled or inactive socket.
        if ($reset > 0 && IPS_InstanceExists($reset) && $this->HasActiveParent()
            && (int)(IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0) === $reset
            && (json_decode(IPS_GetConfiguration($reset), true)['Open'] ?? false)) {
            $timedOut = false;
            $this->SetBuffer('NotifyReadyDuringReset', '0');
            $this->SetBuffer('NotifyResetting', '1');
            try {
                IPS_SetProperty($reset, 'Open', false);
                try {
                    IPS_ApplyChanges($reset);
                } finally {
                    IPS_SetProperty($reset, 'Open', true);
                    $timedOut = $this->ApplySocketOpen($reset);
                }
            } finally {
                $completed = $this->NotifyLocked(function () use ($reset, $timedOut): void {
                    $this->SetBuffer('NotifyResetting', '0');
                    if ($this->GetBuffer('NotifyListening') !== '1') return;
                    if ($timedOut && (int)$this->GetBuffer('NotifyParent') === $reset) {
                        // Symcon owns reconnect. The next ready event must bypass the old retry delay.
                        $this->SetTimerInterval('RecoveryTimer', 0);
                        $this->SetBuffer('NotifyRetryAt', '0');
                        $this->SetNotifyUnavailable(202);
                        $this->SendDebug('RECOVERY', 'Client Socket ' . $reset . ': Waiting for connect timed out – warte auf Status 102', 0);
                        if ($this->GetBuffer('NotifyReadyDuringReset') !== '1') return;
                    }
                    $this->ReconcileNotify(true);
                });
                // A busy state lock must not leave the listener permanently suspended.
                if ($completed === false) $this->SetBuffer('NotifyResetting', '0');
            }
        }
    }

    // Return true only for the native connect timeout while reopening this socket.
    private function ApplySocketOpen(int $parent): bool
    {
        $timedOut = false;
        $previous = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previous, &$timedOut) {
            if (in_array($severity, [E_WARNING, E_USER_WARNING], true)
                && preg_match('~^(?:Warning:\s*)?(?:IPS_ApplyChanges\(\):\s*)?Waiting for connect timed out\.?(?: in [^\r\n]+ on line \d+)?$~iD', trim($message))) {
                $timedOut = true;
                return true;
            }
            return $previous !== null ? $previous($severity, $message, $file, $line) : false;
        });
        try {
            IPS_ApplyChanges($parent);
        } finally {
            restore_error_handler();
        }
        return $timedOut;
    }

    public function ReceiveData(string $JSONString): string
    {
        $frame = $this->NotifyLocked(function () use ($JSONString): ?array {
            $kind = $this->GetBuffer('NotifyPending');
            if ($this->GetBuffer('NotifyListening') !== '1' || !in_array($kind, ['scan', 'notify'], true)) return null;
            try {
                $limit = self::NOTIFY_HEADER_LIMIT + self::NOTIFY_BODY_LIMIT;
                if (strlen($JSONString) > 2 * $limit + 1024) throw new UnexpectedValueException('Socketpaket zu gross');
                $hex = json_decode($JSONString, true)['Buffer'] ?? '';
                if ($hex === '') return null;
                if (!is_string($hex) || strlen($hex) % 2 || !preg_match('/^[0-9a-f]+$/Di', $hex)) {
                    throw new UnexpectedValueException('Ungültiger HEX-Buffer');
                }
                $buffer = $this->GetBuffer('NotifyBuffer');
                if (strlen($buffer) + strlen($hex) / 2 > $limit) throw new UnexpectedValueException('Empfangslimit überschritten');
                $buffer .= hex2bin($hex);
                $body = $this->ExtractNotifyResponse($buffer, $kind);
                if ($body === null) {
                    $this->SetBuffer('NotifyBuffer', $buffer);
                    return null;
                }
                $data = $this->DecodeNotifyXml($body, 'ch' . $kind);
                if ($data === null) throw new UnexpectedValueException('Ungültige XML-Antwort für ' . $kind);
                $this->SetBuffer('NotifyBuffer', '');
                $this->SetBuffer('NotifyPending', 'processing');
                $this->SetBuffer('NotifyDeadline', (string)(microtime(true) + 90));
                return [$this->GetBuffer('NotifyGeneration'), $data];
            } catch (UnexpectedValueException $e) {
                $this->EnterNotifyRecovery($e->getMessage());
                return null;
            }
        });
        if (!is_array($frame)) return '';
        [$generation, $data] = $frame;
        $success = false;
        try {
            $this->ApplyNotifyValues($data, $generation);
            $success = true;
        } finally {
            $this->NotifyLocked(function () use ($generation, $success): void {
                if ($this->GetBuffer('NotifyGeneration') !== $generation
                    || $this->GetBuffer('NotifyPending') !== 'processing') return;
                if (!$success || !$this->HasActiveParent()) {
                    $this->EnterNotifyRecovery('Verarbeitung unterbrochen');
                    return;
                }
                $this->ConfirmNotifyCommunication();
                $this->SendNotifyRequest('/zrap/chnotify', 'notify', true);
            });
        }
        return '';
    }

    private function SetNotifyUnavailable(int $status): void
    {
        $this->SetBuffer('LearningInterrupted', '1');
        $this->SetBuffer('NotifyConnectionStatus', (string)$status);
        $this->SetBuffer('NotifyOnline', '0');
        $this->ClearNotifyRequest();
        if ($this->ReadPropertyBoolean('ShowOnline')) $this->SetValueIfChanged('Online', false);
        $this->SetCommunicationStatus($status);
    }

    private function EnterNotifyRecovery(string $reason): void
    {
        $this->SetNotifyUnavailable(202);
        $this->SendDebug('RECOVERY', $reason, 0);
        if (!$this->HasActiveParent()) {
            $this->SetTimerInterval('RecoveryTimer', 0);
            return;
        }
        $sec = max(5, $this->ReadPropertyInteger('RecoveryInterval'));
        $this->SetBuffer('NotifyRetryAt', (string)(microtime(true) + $sec));
        $this->SetTimerInterval('RecoveryTimer', $sec * 1000);
    }

    private function SendNotifyRequest(string $path, string $kind, bool $completingResponse = false): bool
    {
        if ($this->GetBuffer('NotifyListening') !== '1' || !$this->HasActiveParent()) {
            $this->EnterNotifyRecovery('Senden nicht möglich');
            return false;
        }
        $pending = $this->GetBuffer('NotifyPending');
        if ($pending !== '' && !($completingResponse && $pending === 'processing')) return false;
        $q = "GET " . $path . " HTTP/1.1\r\n" .
             "Host: zeptrion\r\n" .
             "Accept: application/xml,text/xml,*/*\r\n" .
             "Cache-Control: no-cache\r\n" .
             "Connection: keep-alive\r\n\r\n";
        $this->SetBuffer('NotifyRetryAt', '0');
        $this->SetBuffer('NotifyDeadline', (string)(microtime(true) + ($kind === 'notify' ? 40 : 10)));
        $this->SetBuffer('NotifyPending', $kind);
        $this->SetTimerInterval('RecoveryTimer', 5000);
        $this->SendDebug('CHNOTIFY TX', $kind . ' ' . $path, 0);
        try {
            $ok = $this->SendDataToParent(json_encode(['DataID' => self::TX, 'Buffer' => bin2hex($q)]));
        } catch (Throwable $e) {
            $ok = false;
        }
        if ($ok === false) {
            $this->SetBuffer('NotifyPending', '');
            $this->EnterNotifyRecovery('SendDataToParent fehlgeschlagen');
            return false;
        }
        return true;
    }

    private function ExtractNotifyResponse(string $buffer, string $kind): ?string
    {
        $end = strpos($buffer, "\r\n\r\n");
        if (($end === false ? strlen($buffer) : $end + 4) > self::NOTIFY_HEADER_LIMIT) {
            throw new UnexpectedValueException('HTTP-Header zu gross');
        }
        if ($end === false) return null;
        $lines = explode("\r\n", substr($buffer, 0, $end));
        if (!preg_match('/^HTTP\/1\.[01] 200(?:[ \t]|$)/', array_shift($lines))) {
            throw new UnexpectedValueException('HTTP-Status ungleich 200');
        }
        $length = null;
        foreach ($lines as $line) {
            if (!str_contains($line, ':')) throw new UnexpectedValueException('Ungültiger HTTP-Header');
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            if (strtolower($key) === 'transfer-encoding') {
                throw new UnexpectedValueException('Nicht unterstütztes Transfer-Encoding');
            }
            if (strtolower($key) !== 'content-length') continue;
            if ($length !== null || !preg_match('/^[0-9]+$/D', $value)
                || (int)$value < 1 || (int)$value > self::NOTIFY_BODY_LIMIT) {
                throw new UnexpectedValueException('Ungültige Content-Length');
            }
            $length = (int)$value;
        }
        $body = substr($buffer, $end + 4);
        if (strlen($body) > ($length ?? self::NOTIFY_BODY_LIMIT)) {
            throw new UnexpectedValueException('Unerwartete Daten nach HTTP-Antwort');
        }
        if ($length !== null) return strlen($body) === $length ? $body : null;
        // Legacy firmware without a length header. Wait for the complete XML document.
        $root = 'ch' . $kind;
        if (str_contains($body, '</' . $root . '>') || preg_match('~<' . $root . '\s*/>~', $body)) return $body;
        return null;
    }

    public function GetSmartButtonAssignment(int $deviceInstance): string
    {
        $names = [];
        foreach ($this->ReadScenes() as $scene) {
            if ((int)($scene['smartButtonInstance'] ?? 0) !== $deviceInstance) {
                continue;
            }
            $name = trim((string)($scene['name'] ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }
        return implode(', ', array_values(array_unique($names)));
    }
    public function GetSmartButtonAssignments(int $deviceInstance): string
    {
        $result = [];
        foreach ($this->ReadScenes() as $scene) {
            if ((int)($scene['smartButtonInstance'] ?? 0) !== $deviceInstance) {
                continue;
            }
            $targets = [];
            foreach (($scene['targets'] ?? []) as $target) {
                if (!is_array($target)) {
                    continue;
                }
                $type = (string)($target['type'] ?? '');
                if ($type === 'zeptrion') {
                    $instance = (int)($target['instance'] ?? 0);
                    $channel = (int)($target['channel'] ?? 0);
                    $memory = (int)($target['memory'] ?? 0);
                    if ($this->IsDeviceInstance($instance)) {
                        $channelName = trim((string)IPS_GetProperty($instance, 'Channel' . $channel . 'Name'));
                        $deviceName = trim(IPS_GetName($instance));
                        $caption = $channelName !== '' ? $channelName : ($deviceName . ' / Kanal ' . $channel);
                    } else {
                        $caption = 'zeptrionAIR';
                    }
                    $targets[] = $caption . ' → S' . $memory . ' (direkt)';
                } elseif ($type === 'symcon') {
                    $objectID = (int)($target['object'] ?? 0);
                    if (IPS_VariableExists($objectID)) {
                        $targets[] = $this->ObjectPath($objectID) . ' → ' . $this->FormatSmartButtonValue($objectID, $target['value'] ?? null);
                    } elseif (IPS_ScriptExists($objectID)) {
                        $targets[] = $this->ObjectPath($objectID) . ' → Script ausführen';
                    }
                }
            }
            $result[] = [
                'name' => trim((string)($scene['name'] ?? '')) ?: 'Smart-Taster',
                'targets' => $targets
            ];
            if (count($result) >= 4) {
                break;
            }
        }
        return json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    private function FormatSmartButtonValue(int $variableID, mixed $value): string
    {
        $variable = IPS_GetVariable($variableID);
        $profileName = (string)($variable['VariableCustomProfile'] ?: $variable['VariableProfile']);
        if ($profileName !== '' && IPS_VariableProfileExists($profileName)) {
            $profile = IPS_GetVariableProfile($profileName);
            foreach (($profile['Associations'] ?? []) as $association) {
                if ((string)($association['Value'] ?? '') === (string)$value) {
                    return (string)($association['Name'] ?? $value);
                }
            }
            return (string)$value . (string)($profile['Suffix'] ?? '');
        }
        if ((int)$variable['VariableType'] === 0) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'Ein' : 'Aus';
        }
        return (string)$value;
    }
    private function SmartButtonAdminURL(): string
    {
        return '/hook/' . $this->SmartButtonHookName() . '?admin=' . rawurlencode($this->ReadAttributeString('SmartButtonAdminToken'));
    }

    private function AuthorizeSmartButtonAdmin(): bool
    {
        $expected = $this->ReadAttributeString('SmartButtonAdminToken');
        $isPost = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
        $provided = $isPost ? (string)($_SERVER['HTTP_X_ZEPTRION_ADMIN_TOKEN'] ?? '') : (string)($_GET['admin'] ?? '');
        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
            http_response_code(403);
            echo 'Forbidden';
            return false;
        }
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        return true;
    }

    protected function ProcessHookData(): void
    {
        if ((string)($_GET['action'] ?? '') === 'run') {
            $this->RunScene((string)($_GET['scene'] ?? ''), (string)($_GET['token'] ?? ''));
            return;
        }
        if (!$this->AuthorizeSmartButtonAdmin()) return;
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            header('Content-Type: application/json; charset=utf-8');
            set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
                if (!(error_reporting() & $severity)) {
                    return false;
                }
                throw new ErrorException($message, 0, $severity, $file, $line);
            });
            try {
                $rawInput = file_get_contents('php://input');
                if ($rawInput === false) {
                    throw new RuntimeException('Anfragedaten konnten nicht gelesen werden.');
                }
                $in = json_decode($rawInput, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($in)) {
                    throw new RuntimeException('Ungültige Anfrage.');
                }
                switch ((string)($in['op'] ?? '')) {
                case 'program':
                    echo json_encode($this->ProgramScene($in), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    return;
                case 'forget':
                    echo json_encode($this->ForgetScene((string)($in['scene'] ?? '')), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    return;
                case 'select-delete':
                    echo json_encode($this->SelectDelete(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    return;
                case 'tree-children':
                    echo json_encode(['ok' => true, 'items' => $this->GetObjectTreeChildren((int)($in['parent'] ?? 0))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    return;
                case 'tree-search':
                    echo json_encode(['ok' => true, 'items' => $this->SearchObjectTree((string)($in['query'] ?? ''))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    return;
                    case 'object-info':
                        echo json_encode(['ok' => true, 'object' => $this->GetSelectableObjectInfo((int)($in['id'] ?? 0))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        return;
                    case 'scene-reference':
                        $instanceID = (int)($in['instance'] ?? 0);
                        $channel = (int)($in['channel'] ?? 0);
                        $memory = (int)($in['memory'] ?? 0);
                        if (!$this->IsDeviceInstance($instanceID) || $channel < 1 || $channel > 4 || $memory < 1 || $memory > 4) {
                            echo json_encode(['ok' => false, 'message' => 'Ungültiges zeptrionAIR-Ziel.'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                            return;
                        }
                        $referenceJSON = $instanceID === $this->InstanceID
                            ? $this->GetSceneReferenceData($channel, $memory)
                            : (string)call_user_func('ZEPA_GetSceneReferenceData', $instanceID, $channel, $memory);
                        $reference = json_decode($referenceJSON, true);
                        echo json_encode(['ok' => true, 'reference' => is_array($reference) ? $reference : []], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        return;
                }
                echo json_encode(['ok' => false, 'message' => 'Unbekannte Aktion'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } catch (Throwable $e) {
                $this->SendDebug('Webinterface', $e->getMessage(), 0);
                echo json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            return;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo $this->BuildInterface();
    }
    private function ProgramScene(array $in): array
    {
        $name = trim((string)($in['name'] ?? '')) ?: 'Szene';
        $rawTargets = is_array($in['targets'] ?? null) ? $in['targets'] : [];
        $targets = $this->NormalizeTargets($rawTargets);
        $this->SendDebug('SMARTBT TARGETS', 'Anzahl=' . count($targets), 0);
        if ($targets === []) {
            return ['ok' => false, 'message' => 'Bitte mindestens ein Ziel auswählen.'];
        }
        $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($in['scene'] ?? '')) ?: bin2hex(random_bytes(6));
        $sel = $this->SelectSmartButton();
        if (!$sel['success']) {
            return ['ok' => false, 'message' => $sel['message']];
        }
        // Referenzwerte stammen ausschließlich aus dem normalen S1-S4-"Speichern" der Zielinstanz.
        // Der Smart-Taster-Dialog selbst enthält keine manuelle Referenzeingabe.
        foreach ($targets as &$target) {
            if ((string)($target['type'] ?? '') !== 'zeptrion') continue;
            $instance = (int)($target['instance'] ?? 0);
            $channel = (int)($target['channel'] ?? 0);
            $memory = (int)($target['memory'] ?? 0);
            if (!$this->IsDeviceInstance($instance)) continue;
            $json = $instance === $this->InstanceID
                ? $this->GetSceneReferenceData($channel, $memory)
                : (string)call_user_func('ZEPA_GetSceneReferenceData', $instance, $channel, $memory);
            $ref = json_decode($json, true);
            if (is_array($ref) && $ref !== []) $target['reference'] = $ref;
        }
        unset($target);
        $services = [];
        $hasSymconTargets = false;
        $hasReferenceTargets = false;
        $hasZeptrionTargets = false;
        $zeptrionTargetCount = 0;
        foreach ($targets as $target) {
            if ((string)($target['type'] ?? '') === 'zeptrion') {
                $zeptrionTargetCount++;
                $hasZeptrionTargets = true;
                $reference = is_array($target['reference'] ?? null) ? $target['reference'] : null;
                if ($reference !== null) {
                    $hasReferenceTargets = true;
                }
            } elseif ((string)($target['type'] ?? '') === 'symcon') {
                $hasSymconTargets = true;
            }
        }
        // Die zeptrionAIR-API unterstützt mehrere HTTP-Requests auf EINEM Smart-Taster
        // ausdrücklich als JSON-Array. Alle zeptrionAIR-Ziele werden deshalb DIREKT
        // auf den Smart-Taster programmiert. Diese Befehle müssen auch ohne Symcon
        // funktionieren. Der Symcon-Callback ist nur eine zusätzliche Meldung/Aktion
        // und wird immer NACH den direkten zeptrionAIR-Diensten eingetragen.
        $callbackExecutesZeptrion = false;
        // API 5.2.4.3: Jedes zeptrionAIR-Ziel wird als eigener HTTP-Service gespeichert.
        // Ab dem zweiten Array-Element dürfen Attribute weggelassen werden, wenn sie
        // gegenüber dem vorherigen Service unverändert sind. Genau dieses Kurzformat
        // verwenden wir hier. Wichtig: cmdX bleibt der Kanal des ZIELGERÄTS und wird
        // nicht aus der Reihenfolge der Smart-Taster-Ziele erzeugt.
        $previousZeptrionService = null;
        foreach ($targets as $target) {
            if ((string)($target['type'] ?? '') !== 'zeptrion') continue;
            $instance = (int)($target['instance'] ?? 0);
            $host = $this->IsDeviceInstance($instance) ? trim((string)IPS_GetProperty($instance, 'Host')) : '';
            if ($host === '') {
                return ['ok' => false, 'message' => 'Für ein zeptrionAIR-Ziel ist keine Host-Adresse hinterlegt.'];
            }
            // Der gespeicherte Smart-Taster-Service wird später vom zApp selbst ausgeführt.
            // Deshalb den in Symcon konfigurierten DNS-Namen bereits beim Programmieren
            // in eine IPv4-Adresse auflösen, damit der Smartfront keine lokale DNS-Auflösung
            // für Namen wie "zapp-19370098" benötigt.
            $targetIP = gethostbyname($host);
            if ($targetIP === $host && filter_var($host, FILTER_VALIDATE_IP) === false) {
                return ['ok' => false, 'message' => 'Die Host-Adresse des zeptrionAIR-Ziels „' . $host . '“ konnte nicht in eine IPv4-Adresse aufgelöst werden.'];
            }
            if (filter_var($targetIP, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                return ['ok' => false, 'message' => 'Für das zeptrionAIR-Ziel „' . $host . '“ wurde keine gültige IPv4-Adresse ermittelt.'];
            }
            $this->SendDebug('SMARTBT ZIEL-IP', $host . ' -> ' . $targetIP, 0);

            // Vollständiger logischer Service. "typ" wird bei zeptrion /chctrl bewusst
            // nicht mitgesendet – genauso wie im zeptrionAIR-Beispiel auf API-Seite 5-38.
            $fullService = [
                'req' => 'POST',
                'loc' => (string)$targetIP,
                'pth' => '/zrap/chctrl',
                'bdy' => 'cmd' . (int)$target['channel'] . '=recall_s' . (int)$target['memory']
            ];

            if ($previousZeptrionService === null) {
                $services[] = $fullService;
            } else {
                // Nur Werte übertragen, die sich gegenüber dem vorherigen Service ändern.
                // bdy ändert sich für ein anderes Ziel praktisch immer und bleibt erhalten.
                $shortService = [];
                foreach ($fullService as $key => $value) {
                    if (!array_key_exists($key, $previousZeptrionService) || $previousZeptrionService[$key] !== $value) {
                        $shortService[$key] = $value;
                    }
                }
                $services[] = $shortService;
            }
            $previousZeptrionService = $fullService;
        }
        // Symcon soll jeden Druck einer von uns programmierten Smart-Taste mitbekommen,
        // auch wenn die Taste ausschließlich direkte zeptrionAIR-Ziele enthält.
        if ($hasZeptrionTargets || $hasSymconTargets || $hasReferenceTargets) {
            $hh = (string)($_SERVER['HTTP_HOST'] ?? '');
            if ($hh === '') {
                return ['ok' => false, 'message' => 'Symcon-Adresse konnte nicht ermittelt werden.'];
            }
            $p = explode(':', $hh, 2);
            $callback = $this->GetSmartButtonCallbackForInstance((int)$sel['instance'], $id);
            if (!$callback['success']) {
                return ['ok' => false, 'message' => $callback['message']];
            }
            $callbackService = [
                'req' => 'GET',
                'typ' => 'application/x-www-form-urlencoded',
                'loc' => $p[0],
                'prt' => (string)(isset($p[1]) ? (int)$p[1] : 3777),
                'pth' => (string)$callback['path'],
                'bdy' => ''
            ];
            // WICHTIG: Der Callback steht bewusst immer HINTER den direkten zeptrionAIR-
            // Diensten. Damit funktionieren die internen zeptrion-Ziele auch dann,
            // wenn Symcon nicht erreichbar ist. RunScene() führt diese direkten Ziele
            // nicht erneut aus; es verarbeitet nur Referenzen und echte Symcon-Ziele.
            $services[] = $callbackService;
        }
        if ($services === []) {
            return ['ok' => false, 'message' => 'Es konnten keine Smart-Taster-Dienste erzeugt werden.'];
        }

        $payload = count($services) === 1 ? $services[0] : $services;
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            return ['ok' => false, 'message' => 'Smart-Taster-Programm konnte nicht erzeugt werden.'];
        }
        $estimatedBytes = $this->SmartButtonRequestSize((string)$sel['host'], 'POST', '/zapi/smartbt/prgs', $encoded);
        $this->SendDebug('SMARTBT PRGS', 'Dienste=' . count($services) . ' Bytes=' . $estimatedBytes, 0);
        if ($estimatedBytes > 730) {
            return ['ok' => false, 'message' => 'Die Smart-Taster-Szene ist zu gross. zeptrionAIR erlaubt für /zapi/smartbt/prgs maximal 730 Byte inklusive HTTP-Header.'];
        }
        $r = $this->SmartButtonRequest((string)$sel['host'], 'POST', '/zapi/smartbt/prgs', $payload, 5000);
        if (!$r['success']) {
            return ['ok' => false, 'message' => 'Programmierung fehlgeschlagen: ' . $r['message']];
        }
        $entry = [
            'id' => $id,
            'name' => $name,
            'targets' => $targets,
            'callbackExecutesZeptrion' => $callbackExecutesZeptrion,
            'smartButtonHost' => $sel['host'],
            'smartButtonName' => $sel['name'],
            'smartButtonInstance' => $sel['instance']
        ];
        $stored = $this->StoreSmartButtonSceneForInstance((int)$sel['instance'], $entry);
        if (!$stored['success']) {
            return ['ok' => false, 'message' => 'Smart-Taste wurde programmiert, aber die Szene konnte nicht in der erkannten Zielinstanz gespeichert werden: ' . $stored['message']];
        }
        return [
            'ok' => true,
            'message' => 'Smart-Taste wurde an „' . $sel['name'] . '“ erkannt und in der zugehörigen Instanz #' . (int)$sel['instance'] . ' mit „' . $name . '“ programmiert.',
            'scenes' => $stored['scenes']
        ];
    }
    private function SelectDelete(): array
    {
        $s = $this->SelectSmartButton();
        if (!$s['success']) {
            return ['ok' => false, 'message' => $s['message']];
        }
        return ['ok' => true, 'message' => 'Smart-Taste auf „' . $s['name'] . '“ wurde erkannt und zum Löschen ausgewählt.'];
    }
    private function SelectSmartButton(): array
    {
        $devices = $this->GetDeviceHosts();
        if ($devices === []) {
            return ['success' => false, 'message' => 'Keine zeptrionAIR-Geräte mit Host gefunden.'];
        }
        $active = [];
        foreach ($devices as $host => $device) {
            $r = $this->SmartButtonRequest($host, 'POST', '/zapi/smartbt/prgm', ['on' => true, 'ntm' => 60], 4000);
            if ($r['success']) {
                $active[$host] = $device;
            }
        }
        if ($active === []) {
            return ['success' => false, 'message' => 'Programmiermodus konnte auf keinem zApp gestartet werden.'];
        }
        $locked = [];
        foreach (array_keys($active) as $host) {
            $lockName = 'ZEPA_SMART_HTTP_' . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $host);
            if (IPS_SemaphoreEnter($lockName, 0)) {
                $locked[$host] = $lockName;
            } else {
                unset($active[$host]);
            }
        }
        if ($active === []) {
            return ['success' => false, 'message' => 'Gerätekommunikation ist belegt. Smart-Taster-Auswahl konnte nicht gestartet werden.'];
        }
        $this->SendDebug('Smart-Taster', 'Warte auf Tastendruck auf ' . count($active) . ' zApp(s): ' . implode(', ', array_keys($active)), 0);
        $multi = curl_multi_init();
        $handles = [];
        foreach ($active as $host => $device) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => 'http://' . $host . '/zapi/smartbt/prgn',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 2500,
                CURLOPT_TIMEOUT_MS => 65000,
                CURLOPT_HTTPHEADER => ['Connection: close']
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$host] = $ch;
        }
        $selected = '';
        $deadline = microtime(true) + 66;
        do {
            do {
                $status = curl_multi_exec($multi, $running);
            } while ($status === CURLM_CALL_MULTI_PERFORM);
            foreach ($handles as $host => $ch) {
                if ((int)(curl_getinfo($ch)['http_code'] ?? 0) === 200) {
                    $body = (string)curl_multi_getcontent($ch);
                    if ($body !== '') {

                        $json = json_decode($body, true);
                        if (is_array($json) && ($json['prg'] ?? false) === true) {
                            $selected = $host;
                            break 2;
                        }
                    }
                }
            }
            if ($running > 0) {
                curl_multi_select($multi, .2);
            }
        } while ($running > 0 && microtime(true) < $deadline);
        foreach ($handles as $ch) {
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
        foreach ($locked as $lockName) {
            IPS_SemaphoreLeave($lockName);
        }
        if ($selected === '') {
            return ['success' => false, 'message' => 'Keine Smart-Taste erkannt.'];
        }
        $device = $active[$selected];
        $this->SendDebug('Smart-Taster erkannt', 'zApp: ' . $selected . ' / Gerät: ' . $device['name'] . ' / Instanz: ' . $device['instance'], 0);
        return ['success' => true, 'host' => $selected, 'name' => $device['name'], 'instance' => $device['instance']];
    }
    private function SmartButtonRequestSize(string $host, string $method, string $path, string $body): int
    {
        $headers = $method . ' ' . $path . " HTTP/1.1\r\n" .
            'Host: ' . $host . "\r\n" .
            'Content-Type: application/json' . "\r\n" .
            'Content-Length: ' . strlen($body) . "\r\n" .
            "Connection: close\r\n\r\n";
        return strlen($headers) + strlen($body);
    }

    private function SmartButtonRequest(string $host, string $method, string $path, mixed $payload = null, int $timeoutMs = 4000): array
    {
        $lockName = 'ZEPA_SMART_HTTP_' . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $host);
        if (!IPS_SemaphoreEnter($lockName, 0)) {
            return ['success' => false, 'message' => 'Gerätekommunikation ist belegt', 'raw' => '', 'httpCode' => 0];
        }
        try {
            $url = 'http://' . $host . $path;
            $ch = curl_init();
            if ($ch === false) {
                return ['success' => false, 'message' => 'cURL konnte nicht initialisiert werden', 'raw' => '', 'httpCode' => 0];
            }
            $options = [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 2000,
                CURLOPT_TIMEOUT_MS => $timeoutMs,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_PROXY => '',
                CURLOPT_HTTPHEADER => ['Connection: close']
            ];
            if ($payload !== null) {
                $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $options[CURLOPT_POSTFIELDS] = $body;
                $options[CURLOPT_HTTPHEADER] = ['Host: ' . $host, 'Content-Type: application/json', 'Content-Length: ' . strlen((string)$body), 'Connection: close', 'Accept:', 'Expect:'];
                if ($path === '/zapi/smartbt/prgs' && $this->SmartButtonRequestSize($host, $method, $path, (string)$body) > 730) {
                    curl_close($ch);
                    return ['success' => false, 'message' => 'Smart-Taster-Anfrage überschreitet 730 Byte inklusive HTTP-Header.', 'raw' => '', 'httpCode' => 0];
                }
            }
            curl_setopt_array($ch, $options);
            $response = curl_exec($ch);
            $error = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $raw = is_string($response) ? $response : '';
            $this->SendDebug('Smart-Taster', $method . ' ' . $path . ' / HTTP ' . $code, 0);
            return ['success' => $error === '' && $code >= 200 && $code < 300, 'message' => $error !== '' ? $error : 'HTTP ' . $code . ($raw !== '' ? ' / ' . $raw : ''), 'raw' => $raw, 'httpCode' => $code];
        } finally {
            IPS_SemaphoreLeave($lockName);
        }
    }
    private function ForgetScene(string $id): array
    {
        $scenes = array_values(array_filter($this->ReadScenes(), static fn(array $scene): bool => (string)($scene['id'] ?? '') !== $id));
        $this->WriteScenes($scenes);
        return ['ok' => true, 'message' => 'Smart-Taster-Eintrag wurde aus diesem Gerät entfernt.', 'scenes' => $scenes];
    }
    private function RunScene(string $id, string $token): void
    {
        if ($token === '' || !hash_equals($this->ReadAttributeString('SmartButtonToken'), $token)) {
            http_response_code(403);
            echo 'Forbidden';
            return;
        }
        foreach ($this->ReadScenes() as $scene) {
            if ((string)($scene['id'] ?? '') !== $id) {
                continue;
            }
            foreach (($scene['targets'] ?? []) as $target) {
                try {
                    $type = (string)($target['type'] ?? 'zeptrion');
                    if ($type === 'zeptrion' && is_array($target['reference'] ?? null)) {
                        $instanceID = (int)($target['instance'] ?? 0);
                        $referenceJSON = json_encode($target['reference'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        if ($instanceID > 0 && is_string($referenceJSON)) {
                            if ($instanceID === $this->InstanceID) $this->ScheduleSceneReference($referenceJSON);
                            else call_user_func('ZEPA_ScheduleSceneReference', $instanceID, $referenceJSON);
                        }
                    } elseif ($type === 'symcon') {
                        $objectID = (int)($target['object'] ?? 0);
                        if (IPS_VariableExists($objectID)) {
                            RequestAction($objectID, $target['value'] ?? null);
                        } elseif (IPS_ScriptExists($objectID)) {
                            IPS_RunScript($objectID);
                        }
                    } elseif ($type === 'variable') {
                        $objectID = (int)($target['variable'] ?? 0);
                        if (IPS_VariableExists($objectID)) {
                            RequestAction($objectID, $target['value'] ?? null);
                        }
                    } elseif ($type === 'script') {
                        $objectID = (int)($target['script'] ?? 0);
                        if (IPS_ScriptExists($objectID)) {
                            IPS_RunScript($objectID);
                        }
                    }
                } catch (Throwable $e) {
                    $this->SendDebug('Smart-Taster Aktion', $e->getMessage(), 0);
                }
            }
            // Direkte zeptrion-Ziele sind bereits im Smart-Taster selbst gespeichert
            // und werden von diesem unabhängig von IP-Symcon ausgeführt.
            // Der Callback synchronisiert nur Referenzen und führt echte Symcon-Ziele aus.

            echo 'OK';
            return;
        }
        http_response_code(404);
        echo 'Scene not found';
    }
    private function IsSceneReferencePendingForChannel(int $channel): bool
    {
        $pending = json_decode($this->ReadAttributeString('PendingSceneReferences'), true);
        if (!is_array($pending)) return false;
        $now = (int)round(microtime(true) * 1000);
        foreach ($pending as $item) {
            if (!is_array($item)) continue;
            $ref = is_array($item['reference'] ?? null) ? $item['reference'] : [];
            if ((int)($ref['channel'] ?? 0) !== $channel) continue;
            // Solange die Referenz noch nicht angewendet wurde, muss der Kanal
            // vollständig aus der normalen Motor-/Positionsauswertung herausgehalten werden.
            // settleUntil ist nur die kurze Nachlaufsperre NACH dem finalen Referenzwert.
            if (!(bool)($item['applied'] ?? false)) return true;
            if ((int)($item['settleUntil'] ?? 0) >= $now) return true;
        }
        return false;
    }

    private function ApplySceneReferenceEnd(array $ref): void
    {
        $channel = (int)($ref['channel'] ?? 0);
        $type = (string)($ref['type'] ?? '');
        if ($channel < 1 || $channel > 4) return;

        if (isset($this->GetOwnMotorState($channel)['stopCommand'])) return;
        $state = $this->ReadMotorState();
        $key = (string)$channel;
        if (is_array($state[$key] ?? null)) {
            unset($state[$key]['commandDirection'], $state[$key]['commandTarget'], $state[$key]['commandStartPosition'], $state[$key]['startMs']);
            $state[$key]['lastDirection'] = '';
            $state[$key]['lastEvent'] = 0;
            $this->WriteMotorState($state);
        }

        if ($type === 'dimmer') {
            $level = max(0, min(100, (int)($ref['level'] ?? 0)));
            $this->SetValueIfChanged('Ch' . $channel . 'Level', $level);
            $this->SetValueIfChanged('Ch' . $channel . 'DimmerSwitch', (bool)($ref['on'] ?? ($level > 0)));
        } elseif ($type === 'shutter' || $type === 'awning') {
            $position = max(0, min(100, (int)($ref['position'] ?? 0)));
            $this->SetMotorPosition($channel, $position);
            if ($type === 'shutter') {
                $this->SetValueIfChanged('Ch' . $channel . 'Lamella', max(0, min(100, (int)($ref['lamella'] ?? 0))));
            }
        }
        $this->SendDebug('SZENEN-REFERENZ', 'ch'.$channel.' Referenz-Endwert nach vollständigem Vorgang gesetzt', 0);
    }

    private function ObserveSceneReferenceNotify(int $channel, int $value): void
    {
        $pending = json_decode($this->ReadAttributeString('PendingSceneReferences'), true);
        if (!is_array($pending)) return;
        $now = (int)round(microtime(true) * 1000);
        $changed = false;

        foreach ($pending as &$item) {
            if (!is_array($item)) continue;
            $ref = is_array($item['reference'] ?? null) ? $item['reference'] : [];
            if ((int)($ref['channel'] ?? 0) !== $channel || (bool)($item['applied'] ?? false)) continue;
            $type = (string)($ref['type'] ?? '');

            if ($value === 100) {
                if ((int)($item['stopCount'] ?? 0) >= 1 && $type === 'shutter') {
                    $item['lamellaStarted'] = true;
                    $item['firstStopAt'] = 0;
                    $this->SendDebug('SZENEN-REFERENZ', 'ch'.$channel.' Lamellenfahrt erkannt', 0);
                } else {
                    $item['movementStarted'] = true;
                }
                $changed = true;
            } elseif ($value === 0 && (bool)($item['movementStarted'] ?? false)) {
                $item['stopCount'] = (int)($item['stopCount'] ?? 0) + 1;
                if ($type === 'shutter' && (bool)($item['lamellaStarted'] ?? false)) {
                    // Zweiter STOP nach erkannter Gegenfahrt = kompletter Vorgang fertig.
                    $this->ApplySceneReferenceEnd($ref);
                    $item['applied'] = true;
                    $item['settleUntil'] = $now + 1500;
                    $this->SendDebug('SZENEN-REFERENZ', 'ch'.$channel.' finaler STOP nach Lamellenfahrt erkannt', 0);
                } elseif ($type === 'shutter') {
                    // Erster STOP: kurz warten, ob direkt die Lamellen-Gegenfahrt startet.
                    $item['firstStopAt'] = $now;
                    $this->SendDebug('SZENEN-REFERENZ', 'ch'.$channel.' erster STOP erkannt, warte auf mögliche Lamellenfahrt', 0);
                } else {
                    // Markise hat keine Lamellen-Gegenfahrt.
                    $this->ApplySceneReferenceEnd($ref);
                    $item['applied'] = true;
                    $item['settleUntil'] = $now + 1500;
                }
                $changed = true;
            }

            $this->SendDebug('SZENEN-REFERENZ', 'ch'.$channel.' chnotify Event='.$value.' für Referenzabschluss ausgewertet', 0);
        }
        unset($item);
        if ($changed) {
            $this->WriteAttributeString('PendingSceneReferences', json_encode($pending, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    private function SyncMotorCommandStatus(int $channel, int $value): void
    {
        $type = strtolower($this->ReadPropertyString('Channel' . $channel . 'Type'));
        if (!in_array($type, ['shutter', 'awning'], true)) return;
        if ($type === 'awning' && !in_array($value, [0, 2, 4], true)) return;
        if ($type === 'shutter' && ($value < 0 || $value > 4)) return;
        $this->SetValueIfChanged('Ch' . $channel . 'Command', $value);
    }

    private function SyncMotorSceneCommandStatus(int $channel, int $scene): void
    {
        if ($scene < 1 || $scene > 4) return;
        $type = strtolower($this->ReadPropertyString('Channel' . $channel . 'Type'));
        if (!in_array($type, ['shutter', 'awning'], true)) return;
        // Nur sichtbare Szenen sind Bestandteil der Enumeration.
        if (!$this->ReadPropertyBoolean('Channel' . $channel . 'Scene' . $scene . 'Visible')) return;
        $this->SetValueIfChanged('Ch' . $channel . 'Command', 10 + $scene);
    }

    public function ScheduleSceneReference(string $ReferenceJSON): bool
    {
        $lock = 'ZEPA_Motion_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 3000)) {
            return false;
        }
        try {
            return $this->ScheduleSceneReferenceLocked($ReferenceJSON);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function ScheduleSceneReferenceLocked(string $ReferenceJSON): bool
    {
        $ref = json_decode($ReferenceJSON, true);
        if (!is_array($ref)) return false;
        $channel = (int)($ref['channel'] ?? 0);
        $type = (string)($ref['type'] ?? '');
        if ($channel < 1 || $channel > 4 || !in_array($type, ['dimmer', 'shutter', 'awning'], true)) return false;

        // A delayed SmartButton callback cannot take ownership of a newer timed stop.
        if (isset($this->GetOwnMotorState($channel)['stopCommand'])) return false;

        // Die gespeicherte Referenz ist der autoritative Endwert. chnotify wird
        // nur zur Erkennung des tatsächlichen Bewegungsendes verwendet.
        $scene = (int)($ref['scene'] ?? 0);
        if ($scene >= 1 && $scene <= 4) {
            $this->SyncMotorSceneCommandStatus($channel, $scene);
        }

        $now = (int)round(microtime(true) * 1000);
        $pending = json_decode($this->ReadAttributeString('PendingSceneReferences'), true);
        if (!is_array($pending)) $pending = [];
        $pending = array_values(array_filter($pending, static function ($item) use ($channel): bool {
            if (!is_array($item)) return false;
            $r = is_array($item['reference'] ?? null) ? $item['reference'] : [];
            return (int)($r['channel'] ?? 0) !== $channel;
        }));

        // Nur Sicherheitsnetz: normal beendet chnotify den Vorgang ereignisbasiert.
        $full = max(300, $this->EffectiveMotorTime($channel, 'up'), $this->EffectiveMotorTime($channel, 'down'));
        $lamella = $type === 'shutter' ? max(100, $this->ReadPropertyInteger('Channel' . $channel . 'LamellaTimeMs')) : 0;
        $fallback = $type === 'dimmer' ? 35000 : $full + $lamella + 10000;

        $pending[] = [
            'fallbackDue' => $now + $fallback,
            'settleUntil' => 0,
            'applied' => false,
            'movementStarted' => false,
            'lamellaStarted' => false,
            'stopCount' => 0,
            'firstStopAt' => 0,
            'reference' => $ref
        ];
        $this->WriteAttributeString('PendingSceneReferences', json_encode($pending, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->SetTimerInterval('SceneReferenceTimer', 100);
        $this->SendDebug('SZENEN-REFERENZ', 'ch'.$channel.' Szenenabruf überwacht; Abschluss über chnotify', 0);
        return true;
    }

    public function SceneReferenceTick(): void
    {
        $lock = 'ZEPA_Motion_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 0)) {
            return;
        }
        try {
            $this->SceneReferenceTickLocked();
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function SceneReferenceTickLocked(): void
    {
        $pending = json_decode($this->ReadAttributeString('PendingSceneReferences'), true);
        if (!is_array($pending) || $pending === []) {
            $this->SetTimerInterval('SceneReferenceTimer', 0);
            return;
        }

        $now = (int)round(microtime(true) * 1000);
        $left = [];
        foreach ($pending as $item) {
            if (!is_array($item)) continue;
            $ref = is_array($item['reference'] ?? null) ? $item['reference'] : [];
            $channel = (int)($ref['channel'] ?? 0);
            $type = (string)($ref['type'] ?? '');
            $applied = (bool)($item['applied'] ?? false);

            if (!$applied) {
                $firstStopAt = (int)($item['firstStopAt'] ?? 0);
                if ($type === 'shutter' && $firstStopAt > 0 && !(bool)($item['lamellaStarted'] ?? false)) {
                    // Nach dem ersten STOP nur kurz auf eine eventuelle
                    // Lamellen-Gegenfahrt warten. Kommt keine, war der STOP final.
                    $lamellaWait = max(1200, $this->ReadPropertyInteger('Channel' . $channel . 'LamellaTimeMs') + 300);
                    if ($now >= $firstStopAt + $lamellaWait) {
                        $this->ApplySceneReferenceEnd($ref);
                        $item['applied'] = true;
                        $item['settleUntil'] = $now + 1500;
                        $applied = true;
                        $this->SendDebug('SZENEN-REFERENZ', 'ch'.$channel.' Szene beendet; gespeicherten Endwert gesetzt', 0);
                    }
                }

                if (!$applied && $now >= (int)($item['fallbackDue'] ?? 0)) {
                    $this->ApplySceneReferenceEnd($ref);
                    $item['applied'] = true;
                    $item['settleUntil'] = $now + 1500;
                    $applied = true;
                    $this->SendDebug('SZENEN-REFERENZ', 'ch'.$channel.' Sicherheits-Timeout; gespeicherten Endwert gesetzt', 0);
                }
            }

            if ($applied) {
                if ($now < (int)($item['settleUntil'] ?? 0)) $left[] = $item;
            } else {
                $left[] = $item;
            }
        }

        $this->WriteAttributeString('PendingSceneReferences', json_encode($left, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->SetTimerInterval('SceneReferenceTimer', $left === [] ? 0 : 100);
    }

    private function BuildInterface(): string
    {
        $scenes = $this->ReadScenes();
        foreach ($scenes as &$scene) {
            if (!is_array($scene['targets'] ?? null)) {
                continue;
            }
            foreach ($scene['targets'] as &$target) {
                if (!is_array($target)) {
                    continue;
                }
                $type = (string)($target['type'] ?? '');
                $objectID = $type === 'variable' ? (int)($target['variable'] ?? 0) : ($type === 'script' ? (int)($target['script'] ?? 0) : (int)($target['object'] ?? 0));
                if (!in_array($type, ['symcon', 'variable', 'script'], true) || $objectID <= 0) {
                    continue;
                }
                $info = $this->GetSelectableObjectInfo($objectID);
                if ($info !== null) {
                    $target['objectInfo'] = $info;
                } else {
                    $target['objectMissing'] = true;
                }
            }
            unset($target);
        }
        unset($scene);
        $data = json_encode([
            'scenes' => $scenes,
            'zeptrionTargets' => $this->GetTargets()
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $html = <<<'HTML'
<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Smart-Taster</title>
<style>
body{font-family:system-ui,sans-serif;max-width:1000px;margin:28px auto;padding:0 16px;background:#f5f5f5;color:#222}h1{font-size:24px}.card{background:#fff;border-radius:10px;padding:16px;margin:12px 0;box-shadow:0 1px 4px #0002}.row{display:flex;gap:8px;align-items:center;margin:8px 0;flex-wrap:wrap}input,select,button{font:inherit;padding:8px;border:1px solid #bbb;border-radius:6px}input{min-width:150px}select{min-width:180px}button{cursor:pointer}.name{flex:1}.danger{margin-left:auto}.status{padding:12px 0;min-height:24px;font-weight:600}.target{padding-left:12px;border-left:3px solid #ddd}.busy{opacity:.55;pointer-events:none}.hint,.source{color:#666;font-size:14px}.objfield{min-width:330px;text-align:left}.modal{position:fixed;inset:0;background:#0008;display:flex;align-items:center;justify-content:center;z-index:99}.modalbox{background:#fff;width:min(760px,92vw);height:min(650px,84vh);border-radius:10px;padding:14px;display:flex;flex-direction:column}.tree{overflow:auto;flex:1;border:1px solid #ddd;border-radius:6px;padding:6px}.node{margin:1px 0}.nodeRow{display:flex;align-items:center;min-height:30px;border-radius:4px}.nodeRow:hover{background:#eee}.twisty{width:28px;border:0;background:transparent;padding:4px}.nodeLabel{border:0;background:transparent;text-align:left;flex:1;padding:5px}.nodeLabel.selectable{font-weight:500}.children{margin-left:22px}.search{box-sizing:border-box;width:100%;margin:8px 0}.close{margin-left:auto}.modalHead{display:flex;align-items:center;gap:10px}.typeTag{font-size:12px;color:#777;margin-left:8px}.searchResult{display:block;width:100%;text-align:left;border:0;background:transparent;padding:7px;border-radius:4px}.searchResult:hover{background:#eee}
</style></head><body><h1>Smart-Taster konfigurieren</h1><p class="hint">Szene benennen, zeptrionAIR-Ziele direkt oder Symcon-Objekte hinzufügen und danach programmieren.</p><div id="scenes"></div><button id="addScene">+ Szene hinzufügen</button> <button id="clearButton">Smart-Taster löschen</button><div class="status" id="status"></div><script>
const D=__DATA__;let scenes=Array.isArray(D.scenes)?D.scenes:[];const Z=D.zeptrionTargets||[];const cache=new Map();
const el=id=>document.getElementById(id),mk=(t,x)=>{const e=document.createElement(t);if(x!==undefined)e.textContent=x;return e};
function msg(x){el('status').textContent=x||''}function busy(v){document.body.classList.toggle('busy',!!v)}
function opts(s,l,v){s.replaceChildren();l.forEach(x=>{const o=mk('option',x.caption);o.value=x.value;if(String(x.value)===String(v))o.selected=true;s.append(o)})}
async function api(x){try{const r=await fetch('__HOOK__',{method:'POST',headers:{'Content-Type':'application/json','X-Zeptrion-Admin-Token':__ADMIN_TOKEN__},body:JSON.stringify(x)});const raw=await r.text();try{return JSON.parse(raw)}catch(e){return{ok:false,message:'Ungültige Serverantwort: '+raw.trim().slice(0,500)}}}catch(e){return{ok:false,message:e.message}}}
async function objectInfo(id){if(!id)return null;if(cache.has(+id))return cache.get(+id);const r=await api({op:'object-info',id:+id});if(r.ok&&r.object){cache.set(+id,r.object);return r.object}return null}
function referenceText(ref){if(!ref||typeof ref!=='object'||!Object.keys(ref).length)return 'Szenen-Referenz: nicht gespeichert';if(ref.type==='dimmer')return 'Szenen-Referenz: '+Number(ref.level||0)+' %'+(ref.on===false?' (Aus)':'');if(ref.type==='shutter')return 'Szenen-Referenz: Position '+Number(ref.position||0)+' % · Lamelle '+Number(ref.lamella||0)+' %';if(ref.type==='awning')return 'Szenen-Referenz: Position '+Number(ref.position||0)+' %';return 'Szenen-Referenz: nicht erforderlich'}
async function updateReference(t,label){label.textContent='Szenen-Referenz: wird geladen …';const r=await api({op:'scene-reference',instance:+t.instance,channel:+t.channel,memory:+t.memory});label.textContent=r.ok?referenceText(r.reference):'Szenen-Referenz: nicht verfügbar'}
function migrate(t){if(t.type==='variable')return{type:'symcon',object:+t.variable,value:t.value};if(t.type==='script')return{type:'symcon',object:+t.script};return t}
async function pick(t,done){const m=mk('div');m.className='modal';const b=mk('div');b.className='modalbox';const head=mk('div');head.className='modalHead';head.append(mk('h3','Symcon-Objekt auswählen'));const x=mk('button','Schliessen');x.className='close';x.onclick=()=>m.remove();head.append(x);const q=mk('input');q.className='search';q.placeholder='Objekt suchen …';const tree=mk('div');tree.className='tree';b.append(head,q,tree);m.append(b);document.body.append(m);
async function choose(item){if(!item.selectable)return;const full=await api({op:'object-info',id:+item.id});if(!full.ok||!full.object){msg('Objektinformationen konnten nicht geladen werden.');return}t.object=+item.id;t.objectInfo=full.object;t.value=full.object.defaultValue??'';cache.set(+item.id,full.object);m.remove();done()}
async function load(parent,container){container.textContent='Lade …';const r=await api({op:'tree-children',parent});container.replaceChildren();if(!r.ok)return;(r.items||[]).forEach(item=>{const wrap=mk('div');wrap.className='node';const row=mk('div');row.className='nodeRow';const twist=mk('button',item.hasChildren?'▶':'');twist.className='twisty';const label=mk('button',(item.icon||'')+' '+item.name);label.className='nodeLabel'+(item.selectable?' selectable':'');const tag=mk('span',item.type==='variable'?'Variable':item.type==='script'?'Script':'');tag.className='typeTag';row.append(twist,label,tag);wrap.append(row);const children=mk('div');children.className='children';wrap.append(children);let open=false;twist.onclick=async()=>{if(!item.hasChildren)return;open=!open;twist.textContent=open?'▼':'▶';if(open&&children.childNodes.length===0)await load(item.id,children);children.style.display=open?'block':'none'};label.onclick=()=>item.selectable?choose(item):twist.click();container.append(wrap)})}
let timer=0;q.oninput=()=>{clearTimeout(timer);timer=setTimeout(async()=>{const text=q.value.trim();if(text===''){await load(0,tree);return}tree.textContent='Suche …';const r=await api({op:'tree-search',query:text});tree.replaceChildren();(r.items||[]).forEach(item=>{const e=mk('button',(item.type==='variable'?'● ':'▶ ')+item.path);e.className='searchResult';e.onclick=()=>choose(item);tree.append(e)})},180)};await load(0,tree)}
async function valueEditor(t,r){const o=t.objectInfo||await objectInfo(t.object);if(!o||o.type!=='variable')return;if(Array.isArray(o.associations)&&o.associations.length){const s=mk('select');opts(s,o.associations.map(a=>({value:a.value,caption:a.name})),t.value);s.onchange=()=>t.value=o.varType===1?+s.value:o.varType===2?+s.value:s.value;r.append(s);return}if(o.varType===0){const s=mk('select');opts(s,[{value:'false',caption:'Aus / False'},{value:'true',caption:'Ein / True'}],String(t.value));s.onchange=()=>t.value=s.value;r.append(s);return}if((o.varType===1||o.varType===2)&&o.profileMin!==null&&o.profileMax!==null){const min=Number(o.profileMin),max=Number(o.profileMax),rawStep=Number(o.profileStep),step=rawStep>0?rawStep:(o.varType===1?1:0.1),suffix=o.profileSuffix||'';const count=Math.floor((max-min)/step+0.0000001)+1;if(count>0&&count<=500){const s=mk('select');const values=[];for(let i=0;i<count;i++){let v=min+i*step;if(o.varType===1)v=Math.round(v);else v=Math.round(v*1000000)/1000000;values.push({value:v,caption:String(v)+(suffix?' '+suffix.trim():'')})}if(!values.some(x=>Number(x.value)===Number(t.value))&&t.value!==''&&t.value!==undefined)values.push({value:Number(t.value),caption:String(t.value)+(suffix?' '+suffix.trim():'')});values.sort((a,b)=>Number(a.value)-Number(b.value));opts(s,values,t.value===''||t.value===undefined?min:t.value);s.onchange=()=>t.value=o.varType===1?parseInt(s.value,10):parseFloat(s.value);r.append(s);return}const n=mk('input');n.type='number';n.min=String(min);n.max=String(max);n.step=String(step);n.value=t.value===''||t.value===undefined?String(min):String(t.value);n.onchange=()=>t.value=o.varType===1?parseInt(n.value,10):parseFloat(n.value);r.append(n);if(suffix){const u=mk('span',suffix);u.className='source';r.append(u)}return}const v=mk('input');v.placeholder='Wert';v.value=t.value??'';v.oninput=()=>t.value=v.value;r.append(v)}
async function render(){const root=el('scenes');root.replaceChildren();for(const s of scenes){s.targets=(s.targets||[]).map(migrate);const c=mk('div');c.className='card';const top=mk('div');top.className='row';const n=mk('input');n.className='name';n.value=s.name||'';n.oninput=()=>s.name=n.value;const f=mk('button','Löschen');f.className='danger';f.onclick=()=>forget(s.id);top.append(n,f);c.append(top);if(s.smartButtonName){const src=mk('div','Smart-Taster: '+s.smartButtonName+(s.smartButtonHost?' ('+s.smartButtonHost+')':''));src.className='source';c.append(src)}for(let j=0;j<s.targets.length;j++){const t=s.targets[j];const r=mk('div');r.className='row target';if(t.type==='symcon'){const o=t.objectInfo||await objectInfo(t.object);if(o)t.objectInfo=o;const missing=!!t.object&&t.objectMissing&&!o;const p=mk('button',o?o.path:(missing?'Objekt #'+t.object+' nicht mehr vorhanden':'Objekt auswählen …'));p.className='objfield';p.onclick=()=>pick(t,render);r.append(p);if(o){const tag=mk('span',o.type==='script'?'Script':'Variable');tag.className='source';r.append(tag);await valueEditor(t,r)}}else{const q=mk('select');opts(q,Z,String(t.instance||0)+':'+String(t.channel||0));const mem=mk('select');opts(mem,[1,2,3,4].map(x=>({value:x,caption:'S'+x})),t.memory||1);const ref=mk('span');ref.className='source';q.onchange=async()=>{const a=q.value.split(':');t.instance=+a[0];t.channel=+a[1];await updateReference(t,ref)};mem.onchange=async()=>{t.memory=+mem.value;await updateReference(t,ref)};r.append(q,mem);const direct=mk('span','direkt zeptrionAIR → zeptrionAIR');direct.className='source';r.append(direct,ref);await updateReference(t,ref)}const d=mk('button','Entfernen');d.onclick=()=>{s.targets.splice(j,1);render()};r.append(d);c.append(r)}const a=mk('div');a.className='row';const addZ=mk('button','+ zeptrionAIR-Ziel');addZ.onclick=()=>{if(!Z.length){msg('Keine zeptrionAIR-Ziele vorhanden.');return}const v=String(Z[0].value).split(':');s.targets.push({type:'zeptrion',instance:+v[0],channel:+v[1],memory:1});render()};const add=mk('button','+ Symcon-Objekt');add.onclick=()=>{s.targets.push({type:'symcon',object:0});render()};const p=mk('button','Smart-Taste programmieren');p.onclick=()=>program(s);a.append(addZ,add,p);c.append(a);root.append(c)}}
function addScene(){scenes.push({id:Math.random().toString(36).slice(2),name:'Neue Szene',targets:[]});render()}
async function program(s){if(!confirm('Die Smart-Tasten beginnen jetzt zu blinken. Bitte danach die gewünschte blinkende Smart-Taste am Schalter drücken.'))return;msg('Smart-Tasten werden aktiviert. Bitte gewünschte blinkende Smart-Taste drücken …');busy(true);const clean=(s.targets||[]).map(t=>{const x={...t};delete x.objectInfo;return x});const r=await api({op:'program',scene:s.id,name:s.name,targets:clean});busy(false);if(r.ok&&r.scenes)scenes=r.scenes;await render();msg(r.message)}
async function forget(id){const r=await api({op:'forget',scene:id});if(r.ok&&r.scenes)scenes=r.scenes;await render();msg(r.message)}
async function clearButton(){if(!confirm('Die Smart-Tasten beginnen jetzt zu blinken. Bitte danach die Smart-Taste drücken, deren Programmierung gelöscht werden soll.'))return;msg('Smart-Tasten werden aktiviert. Bitte die zu löschende Smart-Taste drücken …');busy(true);const r=await api({op:'select-delete'});busy(false);msg(r.message)}
el('addScene').onclick=addScene;el('clearButton').onclick=clearButton;render();
</script></body></html>
HTML;
        return str_replace(['__DATA__', '__HOOK__', '__ADMIN_TOKEN__'], [$data, '/hook/' . $this->SmartButtonHookName(), json_encode($this->ReadAttributeString('SmartButtonAdminToken'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)], $html);
    }
    private function GetDeviceHosts(): array
    {
        $result = [];
        foreach (IPS_GetInstanceListByModuleID(self::DEVICE_MODULE_ID) as $id) {
            $host = trim((string)IPS_GetProperty($id, 'Host'));
            if ($host === '') {
                continue;
            }
            $name = trim(IPS_GetName($id));
            $result[$host] = ['instance' => $id, 'name' => $name !== '' ? $name : $host];
        }
        ksort($result, SORT_NATURAL);
        return $result;
    }
    private function GetTargets(): array
    {
        $result = [];
        foreach (IPS_GetInstanceListByModuleID(self::DEVICE_MODULE_ID) as $id) {
            $count = max(1, min(4, (int)IPS_GetProperty($id, 'Channels')));
            for ($channel = 1; $channel <= $count; $channel++) {
                if (strtolower((string)IPS_GetProperty($id, 'Channel' . $channel . 'Type')) === 'unused') {
                    continue;
                }
                $name = trim((string)IPS_GetProperty($id, 'Channel' . $channel . 'Name'));
                if ($name === '') {
                    $name = IPS_GetName($id) . ' / Kanal ' . $channel;
                }
                $result[] = ['value' => $id . ':' . $channel, 'caption' => $name, 'instance' => $id, 'channel' => $channel];
            }
        }
        usort($result, static fn($a, $b) => strnatcasecmp($a['caption'], $b['caption']));
        return $result;
    }
    private function GetObjectTreeChildren(int $parentID): array
    {
        $ids = $parentID === 0 ? IPS_GetChildrenIDs(0) : (IPS_ObjectExists($parentID) ? IPS_GetChildrenIDs($parentID) : []);
        $items = [];
        foreach ($ids as $id) {
            $info = $this->GetTreeObjectInfo((int)$id);
            if ($info !== null) {
                $items[] = $info;
            }
        }
        usort($items, static function (array $a, array $b): int {
            $rank = static function (array $item): int {
                $id = (int)($item['id'] ?? 0);
                if ($id > 0 && IPS_ObjectExists($id)) {
                    $object = IPS_GetObject($id);
                    $objectType = (int)($object['ObjectType'] ?? -1);
                    if ($objectType === 0) {
                        return 0;
                    }
                    if ($objectType === 1) {
                        return 1;
                    }
                }
                return 2;
            };
            $ra = $rank($a);
            $rb = $rank($b);
            return $ra === $rb ? strnatcasecmp((string)$a['name'], (string)$b['name']) : ($ra <=> $rb);
        });
        return $items;
    }
    private function SearchObjectTree(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        $needle = mb_strtolower($query);
        $items = [];
        foreach (IPS_GetObjectList() as $id) {
            if (!IPS_VariableExists($id) && !IPS_ScriptExists($id)) {
                continue;
            }
            $path = $this->ObjectPath($id);
            if (mb_strpos(mb_strtolower($path), $needle) === false) {
                continue;
            }
            $info = $this->GetSelectableObjectInfo($id);
            if ($info !== null) {
                $items[] = $info;
            }
            if (count($items) >= 100) {
                break;
            }
        }
        usort($items, static fn(array $a, array $b): int => strnatcasecmp((string)$a['path'], (string)$b['path']));
        return $items;
    }
    private function GetTreeObjectInfo(int $id): ?array
    {
        if (!IPS_ObjectExists($id)) {
            return null;
        }
        $selectable = IPS_VariableExists($id) || IPS_ScriptExists($id);
        $type = IPS_VariableExists($id) ? 'variable' : (IPS_ScriptExists($id) ? 'script' : 'container');
        return [
            'id' => $id,
            'name' => IPS_GetName($id),
            'path' => $this->ObjectPath($id),
            'type' => $type,
            'selectable' => $selectable,
            'hasChildren' => count(IPS_GetChildrenIDs($id)) > 0,
            'icon' => $type === 'variable' ? '●' : ($type === 'script' ? '▶' : '▸')
        ];
    }
    private function GetSelectableObjectInfo(int $id): ?array
    {
        if (IPS_VariableExists($id)) {
            $variable = IPS_GetVariable($id);
            $profileName = (string)($variable['VariableCustomProfile'] ?: $variable['VariableProfile']);
            $associations = [];
            $profileMin = null;
            $profileMax = null;
            $profileStep = null;
            $profileSuffix = '';
            if ($profileName !== '' && IPS_VariableProfileExists($profileName)) {
                $profile = IPS_GetVariableProfile($profileName);
                foreach (($profile['Associations'] ?? []) as $association) {
                    $associations[] = ['value' => $association['Value'], 'name' => $association['Name']];
                }
                $profileMin = $profile['MinValue'] ?? null;
                $profileMax = $profile['MaxValue'] ?? null;
                $profileStep = $profile['StepSize'] ?? null;
                $profileSuffix = (string)($profile['Suffix'] ?? '');
            }
            return [
                'id' => $id,
                'name' => IPS_GetName($id),
                'path' => $this->ObjectPath($id),
                'type' => 'variable',
                'selectable' => true,
                'varType' => (int)$variable['VariableType'],
                'associations' => $associations,
                'profileMin' => $profileMin,
                'profileMax' => $profileMax,
                'profileStep' => $profileStep,
                'profileSuffix' => $profileSuffix,
                'defaultValue' => (int)$variable['VariableType'] === 0 ? 'false' : ($profileMin ?? '')
            ];
        }
        if (IPS_ScriptExists($id)) {
            return [
                'id' => $id,
                'name' => IPS_GetName($id),
                'path' => $this->ObjectPath($id),
                'type' => 'script',
                'selectable' => true
            ];
        }
        return null;
    }
    private function ObjectPath(int $id): string
    {
        $parts = [];
        $current = $id;
        for ($i = 0; $i < 20 && $current > 0; $i++) {
            $parts[] = IPS_GetName($current);
            $current = IPS_GetParent($current);
        }
        return implode(' / ', array_reverse($parts));
    }
    private function NormalizeTargets(array $targets): array
    {
        $out = [];
        foreach ($targets as $target) {
            if (!is_array($target)) {
                continue;
            }
            $type = (string)($target['type'] ?? 'zeptrion');
            if ($type === 'zeptrion') {
                $instance = (int)($target['instance'] ?? 0);
                $channel = (int)($target['channel'] ?? 0);
                $memory = (int)($target['memory'] ?? 0);
                if ($this->IsDeviceInstance($instance) && $channel >= 1 && $channel <= 4 && $memory >= 1 && $memory <= 4) {
                    $out[] = ['type' => 'zeptrion', 'instance' => $instance, 'channel' => $channel, 'memory' => $memory];
                }
            } elseif ($type === 'symcon') {
                $id = (int)($target['object'] ?? 0);
                if (IPS_VariableExists($id)) {
                    $variable = IPS_GetVariable($id);
                    $value = $target['value'] ?? '';
                    switch ((int)$variable['VariableType']) {
                        case 0: $value = filter_var($value, FILTER_VALIDATE_BOOLEAN); break;
                        case 1: $value = (int)$value; break;
                        case 2: $value = (float)$value; break;
                        default: $value = (string)$value;
                    }
                    $out[] = ['type' => 'symcon', 'object' => $id, 'value' => $value];
                } elseif (IPS_ScriptExists($id)) {
                    $out[] = ['type' => 'symcon', 'object' => $id];
                }
            } elseif ($type === 'variable') {
                $id = (int)($target['variable'] ?? 0);
                if (IPS_VariableExists($id)) {
                    $out[] = ['type' => 'symcon', 'object' => $id, 'value' => $target['value'] ?? ''];
                }
            } elseif ($type === 'script') {
                $id = (int)($target['script'] ?? 0);
                if (IPS_ScriptExists($id)) {
                    $out[] = ['type' => 'symcon', 'object' => $id];
                }
            }
        }
        return $out;
    }
    private function IsDeviceInstance(int $id): bool
    {
        if ($id <= 0 || !IPS_InstanceExists($id)) {
            return false;
        }
        $instance = IPS_GetInstance($id);
        return (string)($instance['ModuleInfo']['ModuleID'] ?? '') === self::DEVICE_MODULE_ID;
    }
    private function ReadScenes(): array
    {
        $data = json_decode($this->ReadAttributeString('SmartButtonScenes'), true);
        return is_array($data) ? $data : [];
    }
    private function WriteScenes(array $scenes): void
    {
        $this->WriteAttributeString('SmartButtonScenes', json_encode(array_values($scenes), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
