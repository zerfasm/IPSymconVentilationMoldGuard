<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/BuildingPhysics.php';
require_once __DIR__ . '/../libs/ModuleHelper.php';

/**
 * Lüftung & Schimmelschutz (VentilationMoldGuard)
 *
 * Weiterentwicklung von "VentilationMonitoring" (Ch. Damsky, CC BY-NC-SA 4.0):
 *   - Fensterüberwachung, Temperaturabsenkung und Benachrichtigung (übernommen, eigenständig ohne Submodule)
 *   - Wandoberflächentemperatur, Taupunkt, TF60/TF70/TF80, Oberflächenfeuchte, Temperaturfaktor fRsi
 *   - Schimmelrisiko in 5 Stufen inkl. Dauer kritischer Bedingungen (24 h / 7 Tage)
 *   - Lüftungsempfehlung (Raumfeuchte, Oberflächenfeuchte, Feuchtespitzen), Stoßlüftdauer
 *   - Kalibrierung des Wandmodells per Thermometer-Messung
 *   - Lüftungswärmeverlust (Leistung, Energie je Lüftung und Tag)
 */
class VentilationMoldGuard extends IPSModule
{
    use VMGModuleHelper;

    public const IS_INVALIDCONFIG = 201;

    public const LOWERING_MODE_TEMP = 0;
    public const LOWERING_MODE_TRIGGER = 1;
    public const LOWERING_MODE_SCRIPT = 2;

    public const TEMP_CHANGE_KEEP = 0;
    public const TEMP_CHANGE_STOP = 1;
    public const TEMP_CHANGE_IGNORE = 2;

    public const TIMEUNIT_SECONDS = 0;
    public const TIMEUNIT_MINUTES = 1;
    public const TIMEUNIT_HOURS = 2;
    public const TIMEUNIT_DAYS = 3;

    public const CLOSURE_CLOSE = 0;
    public const CLOSURE_TILT = 1;
    public const CLOSURE_OPEN = 2;

    public const RISK_NONE = 0;
    public const RISK_LOW = 1;
    public const RISK_ELEVATED = 2;
    public const RISK_HIGH = 3;
    public const RISK_CONDENSATION = 4;

    public const ADVICE_NONE = 0;
    public const ADVICE_RECOMMENDED = 1;
    public const ADVICE_URGENT = 2;
    public const ADVICE_NOT_USEFUL = 3;
    public const ADVICE_RUNNING = 4;
    public const ADVICE_CLOSE = 5;

    public const WALL_MODE_U = 0;
    public const WALL_MODE_RT = 1;
    public const WALL_MODE_FRSI = 2;
    public const WALL_MODE_SENSOR = 3;
    public const WALL_MODE_MEASURED = 4;

    /** Mindest-Temperaturdifferenz innen/außen für eine Kalibriermessung (K) */
    public const CALIB_MIN_DELTA = 10.0;
    public const CALIB_GOOD_DELTA = 15.0;

    /** Situation vor der Wand -> innerer Wärmeübergangswiderstand Rsi (m²K/W) */
    public const WALL_SITUATION_FREE = 0;       // freie, ungestörte Wandfläche: 0,13 (DIN EN ISO 6946)
    public const WALL_SITUATION_DIN = 1;        // Bemessungswert Schimmelnachweis, Außenecke, Vorhang: 0,25 (DIN 4108-2)
    public const WALL_SITUATION_FURNITURE = 2;  // freistehender Schrank/Möbel vor der Außenwand: 0,50 (DIN 4108-8)
    public const WALL_SITUATION_BUILTIN = 3;    // Einbauschrank direkt an der Außenwand: 1,00 (DIN 4108-8)
    public const WALL_SITUATION_CUSTOM = 4;     // eigener Wert

    public const ROOM_LIVING = 0;
    public const ROOM_BEDROOM = 1;
    public const ROOM_BATH = 2;
    public const ROOM_CELLAR = 3;
    public const ROOM_CUSTOM = 4;

    public const VENT_STATUS_NOT_NEEDED = 0;  // Raumfeuchte heute durchgehend unter dem Richtwert
    public const VENT_STATUS_PENDING = 1;     // Feuchte war erhöht, noch keine ausreichende Lüftung
    public const VENT_STATUS_DONE = 2;        // heute ausreichend gelüftet

    public const SENSOR_OK = 0;
    public const SENSOR_STALE = 1;
    public const SENSOR_IMPLAUSIBLE = 2;

    /** Rsi für den Nachweis des Mindestwärmeschutzes nach DIN 4108-2 */
    public const RSI_DIN = 0.25;

    /** Mindestwert Temperaturfaktor nach DIN 4108-2 */
    public const FRSI_MIN = 0.70;

    /** Rsi einer ungestörten Wandfläche (für die Kalibrierung per Messung) */
    public const RSI_FLAT = 0.13;

    /** Hysterese (%-Punkte relative Oberflächenfeuchte) beim Absinken der Risikostufe */
    public const RISK_HYSTERESIS = 2.0;

    private const SEMAPHORE_TIMEOUT = 5000;

    private $SemaphoreID;

    public function __construct($InstanceID)
    {
        parent::__construct($InstanceID);
        $this->SemaphoreID = __CLASS__ . '_' . $InstanceID;
    }

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyBoolean('module_disable', false);

        // Fenster
        $this->RegisterPropertyString('open_conditions', json_encode([]));
        $this->RegisterPropertyString('tilt_conditions', json_encode([]));

        // Lüftungen zählen und Erinnerungen
        $this->RegisterPropertyInteger('vent_min_duration', 3);
        $this->RegisterPropertyInteger('open_too_long', 20);
        $this->RegisterPropertyInteger('overdue_hours', 8);

        // Temperaturabsenkung
        $this->RegisterPropertyBoolean('monitoring_control', false);
        $this->RegisterPropertyInteger('delay_value', 30);
        $this->RegisterPropertyInteger('delay_varID', 0);
        $this->RegisterPropertyInteger('delay_timeunit', self::TIMEUNIT_SECONDS);
        $this->RegisterPropertyFloat('heating_limit', 18);
        $this->RegisterPropertyInteger('lowering_mode', self::LOWERING_MODE_TEMP);
        $this->RegisterPropertyFloat('lowering_temp_value', 12);
        $this->RegisterPropertyInteger('lowering_temp_varID', 0);
        $this->RegisterPropertyInteger('lowering_trigger', 1);
        $this->RegisterPropertyInteger('lowering_scriptID', 0);
        $this->RegisterPropertyString('lowering_targets', json_encode([]));
        $this->RegisterPropertyInteger('lowering_temp_change', self::TEMP_CHANGE_KEEP);
        $this->RegisterPropertyString('durations', json_encode([]));

        // Benachrichtigung
        $this->RegisterPropertyString('notice_script', '');
        $this->RegisterPropertyInteger('pause_value', 0);
        $this->RegisterPropertyInteger('pause_varID', 0);
        $this->RegisterPropertyInteger('pause_timeunit', self::TIMEUNIT_MINUTES);
        $this->RegisterPropertyInteger('max_repetitions', 0);
        $this->RegisterPropertyBoolean('notification_control', false);

        // Messwerte
        $this->RegisterPropertyInteger('outside_temp_varID', 0);
        $this->RegisterPropertyInteger('outside_hum_varID', 0);
        $this->RegisterPropertyInteger('indoor_temp_varID', 0);
        $this->RegisterPropertyInteger('indoor_hum_varID', 0);
        $this->RegisterPropertyInteger('air_pressure_varID', 0);
        $this->RegisterPropertyInteger('altitude', 0);
        $this->RegisterPropertyBoolean('air_pressure_sealevel', false);
        $this->RegisterPropertyInteger('update_interval', 1);
        $this->RegisterPropertyInteger('sensor_timeout', 120);
        $this->RegisterPropertyBoolean('show_sensor_links', true);

        // Feuchte
        $this->RegisterPropertyBoolean('with_calculations', true);
        $this->RegisterPropertyBoolean('with_reduce_humidity', false);
        $this->RegisterPropertyFloat('reduce_humidity_hysteresis', 0.8);

        // Schimmelschutz
        $this->RegisterPropertyBoolean('with_mold_protection', true);
        $this->RegisterPropertyInteger('wall_mode', self::WALL_MODE_U);
        $this->RegisterPropertyFloat('wall_u_value', 0);
        $this->RegisterPropertyFloat('thermal_resistance', 0);
        $this->RegisterPropertyFloat('wall_frsi', 0.70);
        $this->RegisterPropertyInteger('wall_temp_varID', 0);
        $this->RegisterPropertyInteger('calib_spot', self::WALL_SITUATION_FREE);
        $this->RegisterPropertyInteger('wall_situation', self::WALL_SITUATION_DIN);
        $this->RegisterPropertyFloat('wall_rsi', 0.25);
        $this->RegisterPropertyFloat('outside_temp_smoothing', 0);
        $this->RegisterPropertyFloat('mold_warn_humidity', 70);
        $this->RegisterPropertyFloat('mold_alarm_humidity', 80);
        $this->RegisterPropertyFloat('critical_hours_limit', 12);
        $this->RegisterPropertyInteger('critical_days_limit', 3);
        $this->RegisterPropertyInteger('mold_notify_level', self::RISK_HIGH);

        // Lüftungsempfehlung
        $this->RegisterPropertyBoolean('with_advice', true);
        $this->RegisterPropertyInteger('room_type', self::ROOM_LIVING);
        $this->RegisterPropertyFloat('indoor_hum_max', 60);
        $this->RegisterPropertyBoolean('with_peak_detection', true);
        $this->RegisterPropertyFloat('peak_rise', 10);
        $this->RegisterPropertyInteger('peak_window', 10);

        // Sprachausgabe (Echo Remote)
        $this->RegisterPropertyString('tts_devices', json_encode([]));
        $this->RegisterPropertyString('tts_room', '');
        $this->RegisterPropertyBoolean('tts_on_done', true);
        $this->RegisterPropertyString('tts_text_done', 'Im Raum {room} ist genug gelüftet. Bitte das Fenster schließen.');
        $this->RegisterPropertyBoolean('tts_on_urgent', false);
        $this->RegisterPropertyString('tts_text_urgent', 'Im Raum {room} sollte jetzt gelüftet werden. Die Luftfeuchte beträgt {humidity} Prozent.');
        $this->RegisterPropertyBoolean('tts_on_too_long', true);
        $this->RegisterPropertyString('tts_text_too_long', 'Im Raum {room} ist das Fenster seit {minutes} Minuten offen. Bitte schließen, damit die Wände nicht auskühlen.');
        $this->RegisterPropertyBoolean('tts_on_overdue', true);
        $this->RegisterPropertyString('tts_text_overdue', 'Im Raum {room} wurde seit {hours} Stunden nicht gelüftet. Die Luftfeuchte beträgt {humidity} Prozent.');
        $this->RegisterPropertyInteger('tts_repeat', 5);
        $this->RegisterPropertyInteger('tts_repeat_max', 2);
        $this->RegisterPropertyBoolean('tts_quiet_enabled', true);
        $this->RegisterPropertyString('tts_quiet_from', json_encode(['hour' => 22, 'minute' => 0, 'second' => 0]));
        $this->RegisterPropertyString('tts_quiet_to', json_encode(['hour' => 7, 'minute' => 0, 'second' => 0]));

        // Energie
        $this->RegisterPropertyBoolean('with_energy', false);
        $this->RegisterPropertyFloat('room_area', 20);
        $this->RegisterPropertyFloat('room_height', 2.5);
        $this->RegisterPropertyFloat('ach_tilt', 2.0);
        $this->RegisterPropertyFloat('ach_open', 10.0);

        // Protokoll und Darstellung
        $this->RegisterPropertyBoolean('with_log', true);
        $this->RegisterPropertyInteger('log_max', 50);
        $this->RegisterPropertyBoolean('log_vent', true);
        $this->RegisterPropertyBoolean('log_advice', true);
        $this->RegisterPropertyBoolean('log_warn', true);
        $this->RegisterPropertyBoolean('log_mold', true);
        $this->RegisterPropertyBoolean('log_control', true);
        $this->RegisterPropertyBoolean('log_speech', false);
        $this->RegisterPropertyBoolean('group_variables', true);

        $this->RegisterAttributeString('protocol', json_encode([]));
        $this->RegisterAttributeString('logstate', json_encode([]));
        $this->RegisterAttributeString('grouped', json_encode([]));

        $this->RegisterAttributeString('state', json_encode([]));
        $this->RegisterAttributeString('climate', json_encode([]));
        $this->RegisterAttributeString('activity', json_encode([]));
        $this->RegisterAttributeString('calibration', json_encode([]));
        $this->RegisterAttributeString('announce', json_encode([]));
        $this->RegisterAttributeString('ventilation', json_encode([]));

        $this->RegisterTimer('CheckTimer', 0, 'IPS_RequestAction(' . $this->InstanceID . ', "CheckTimer", "");');
        $this->RegisterTimer('ClimateTimer', 0, 'IPS_RequestAction(' . $this->InstanceID . ', "UpdateClimate", "");');
        $this->RegisterTimer('DailyReset', 0, 'IPS_RequestAction(' . $this->InstanceID . ', "DailyReset", "");');

        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
    }

    public function Destroy()
    {
        parent::Destroy();
    }

    public function MessageSink($timestamp, $senderID, $message, $data)
    {
        parent::MessageSink($timestamp, $senderID, $message, $data);

        if ($message == IPS_KERNELMESSAGE && $data[0] == KR_READY) {
            if ($this->ReadPropertyBoolean('module_disable') == false) {
                IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ', "MaintainGroups", "");');
                IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ', "RestoreState", "");');
            } else {
                IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ', "StopVentilation", "");');
            }
            return;
        }

        if (IPS_GetKernelRunlevel() == KR_READY && $message == VM_UPDATE && $data[1] == true /* changed */) {
            $this->SendDebug(__FUNCTION__, 'senderID=' . $senderID . ', value=' . print_r($data[0], true), 0);
            IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ', "CheckConditions", "");');
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Konfiguration
    // ------------------------------------------------------------------------------------------------------------

    private function GetJsonProperty(string $name): array
    {
        $j = @json_decode($this->ReadPropertyString($name), true);
        return is_array($j) ? $j : [];
    }

    private function GetJsonAttribute(string $name): array
    {
        $j = @json_decode($this->ReadAttributeString($name), true);
        return is_array($j) ? $j : [];
    }

    private function HasWindowConditions(): bool
    {
        return $this->ConditionIsDefined('open_conditions') || $this->ConditionIsDefined('tilt_conditions');
    }

    /**
     * Bedingung nur dann als festgelegt werten, wenn sie mindestens eine Regel enthält.
     * Eine leere Bedingung (z. B. nur aufgeklappt und gespeichert) gilt in Symcon als erfüllt
     * und würde sonst dauerhaft "Fenster offen" melden.
     */
    private function ConditionIsDefined(string $prop): bool
    {
        foreach ($this->GetJsonProperty($prop) as $condition) {
            foreach (($condition['rules'] ?? []) as $rules) {
                if (is_array($rules) && $rules != []) {
                    return true;
                }
            }
        }
        return false;
    }

    private function CheckModuleConfiguration(): array
    {
        $r = [];

        $with_calculations = $this->ReadPropertyBoolean('with_calculations');
        $with_reduce_humidity = $this->ReadPropertyBoolean('with_reduce_humidity');
        $with_mold_protection = $this->ReadPropertyBoolean('with_mold_protection');
        $with_advice = $this->ReadPropertyBoolean('with_advice');
        $with_energy = $this->ReadPropertyBoolean('with_energy');

        if ($this->HasWindowConditions() == false && !$with_calculations && !$with_reduce_humidity && !$with_mold_protection && !$with_advice && !$with_energy) {
            $r[] = $this->Translate('Nichts zu tun: Fensterbedingung definieren oder mindestens eine Funktion aktivieren');
        }

        $required = [];
        if ($with_reduce_humidity) {
            $required['Entfeuchten durch Lüften möglich'] = ['outside_temp_varID', 'outside_hum_varID', 'indoor_temp_varID', 'indoor_hum_varID'];
        }
        if ($with_mold_protection) {
            $fields = ['indoor_temp_varID', 'indoor_hum_varID'];
            $wall_mode = $this->ReadPropertyInteger('wall_mode');
            if ($wall_mode == self::WALL_MODE_SENSOR) {
                $fields[] = 'wall_temp_varID';
            } else {
                $fields[] = 'outside_temp_varID';
            }
            $required['Schimmelschutz'] = $fields;
        }
        if ($with_advice) {
            $required['Lüftungsempfehlung'] = ['indoor_temp_varID', 'indoor_hum_varID'];
        }
        if ($with_energy) {
            $required['Lüftungswärmeverlust'] = ['outside_temp_varID', 'indoor_temp_varID'];
        }
        $captions = [
            'outside_temp_varID' => 'Außentemperatur',
            'outside_hum_varID'  => 'Relative Luftfeuchte (außen)',
            'indoor_temp_varID'  => 'Raumtemperatur (innen)',
            'indoor_hum_varID'   => 'Relative Luftfeuchte (innen)',
            'wall_temp_varID'    => 'Wandoberflächentemperatur (Sensor)',
        ];
        foreach ($required as $function => $fields) {
            foreach ($fields as $field) {
                if ($this->VMG_VariableIsValid($this->ReadPropertyInteger($field)) == false) {
                    $r[] = $this->VMG_TranslateFormat('Funktion "{function}" benötigt das Feld "{field}"', [
                        '{function}' => $this->Translate($function),
                        '{field}'    => $this->Translate($captions[$field]),
                    ]);
                }
            }
        }

        if ($with_mold_protection) {
            switch ($this->ReadPropertyInteger('wall_mode')) {
                case self::WALL_MODE_U:
                    $u = $this->ReadPropertyFloat('wall_u_value');
                    if ($u <= 0 || $this->CalcWallFRsi() === null) {
                        $r[] = $this->Translate('U-Wert der Außenwand muss zwischen 0 und 5,8 W/m²K liegen');
                    }
                    break;
                case self::WALL_MODE_RT:
                    if ($this->CalcWallFRsi() === null) {
                        $r[] = $this->Translate('Wärmedurchgangswiderstand RT der Außenwand muss größer als 0,17 m²K/W (Rsi + Rse) sein');
                    }
                    break;
                case self::WALL_MODE_MEASURED:
                    if ($this->CalcWallFRsi() === null) {
                        $r[] = $this->Translate('Wandmodell "Messung": Bitte eine Messung der Wandtemperatur übernehmen (Wand-Kalibrierung)');
                    }
                    break;
                case self::WALL_MODE_FRSI:
                    $f = $this->ReadPropertyFloat('wall_frsi');
                    if ($f <= 0 || $f >= 1) {
                        $r[] = $this->Translate('Temperaturfaktor fRsi muss zwischen 0 und 1 liegen');
                    }
                    break;
            }
            if ($this->ReadPropertyFloat('mold_warn_humidity') >= $this->ReadPropertyFloat('mold_alarm_humidity')) {
                $r[] = $this->Translate('Schwelle "Erhöht" muss kleiner als Schwelle "Hoch" sein');
            }
        }

        if ($this->GetJsonProperty('tts_devices') != [] && $with_advice == false) {
            $r[] = $this->Translate('Für Ansagen muss die Lüftungsempfehlung aktiviert sein');
        }

        if ($with_energy && $this->GetRoomVolume() <= 0) {
            $r[] = $this->Translate('Raumfläche und Raumhöhe müssen größer als 0 sein');
        }

        $max_repetitions = $this->ReadPropertyInteger('max_repetitions');
        if ($max_repetitions != 0) {
            if ($this->ReadPropertyInteger('pause_value') == 0 && $this->VMG_VariableIsValid($this->ReadPropertyInteger('pause_varID')) == false) {
                $r[] = $this->Translate('Anzahl der Wiederholungen ist konfiguriert, aber weder fester Wert noch Variable für die Pause');
            }
        }

        foreach ($r as $msg) {
            $this->SendDebug(__FUNCTION__, $msg, 0);
        }
        return $r;
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->InstallProfiles();

        // Referenzen
        $this->VMG_UnregisterAllReferences();
        $refProps = [
            'delay_varID', 'pause_varID', 'lowering_temp_varID', 'lowering_scriptID',
            'outside_temp_varID', 'outside_hum_varID', 'indoor_temp_varID', 'indoor_hum_varID',
            'air_pressure_varID', 'wall_temp_varID',
        ];
        foreach ($refProps as $prop) {
            $id = $this->ReadPropertyInteger($prop);
            if ($this->VMG_IsValidID($id) && IPS_ObjectExists($id)) {
                $this->RegisterReference($id);
            }
        }

        // auf Änderung überwachte Variablen
        $watchIDs = $this->GetConditionVariableIDs();
        foreach ($this->GetJsonProperty('lowering_targets') as $target) {
            $id = (int) ($target['varID'] ?? 0);
            if ($this->VMG_VariableIsValid($id)) {
                $this->RegisterReference($id);
            }
        }
        foreach ($watchIDs as $id) {
            $this->RegisterReference($id);
        }
        foreach ($this->GetJsonProperty('tts_devices') as $dev) {
            $id = (int) ($dev['instanceID'] ?? 0);
            if ($this->VMG_IsValidID($id) && IPS_InstanceExists($id)) {
                $this->RegisterReference($id);
            }
        }
        foreach (['outside_temp_varID', 'outside_hum_varID', 'indoor_temp_varID', 'indoor_hum_varID', 'air_pressure_varID', 'wall_temp_varID'] as $prop) {
            $id = $this->ReadPropertyInteger($prop);
            if ($this->VMG_VariableIsValid($id) && in_array($id, $watchIDs) == false) {
                $watchIDs[] = $id;
            }
        }

        $this->VMG_UnregisterMessagesOfType(VM_UPDATE);

        $this->MaintainVariables();
        $this->MaintainGroups(); // legt auch die Links auf die Sensoren an
        $this->RenderProtocol($this->GetJsonAttribute('protocol'));

        $configErrors = $this->CheckModuleConfiguration();
        if ($configErrors != []) {
            if ($this->GetStatus() != self::IS_INVALIDCONFIG) {
                $this->Log('error', 'Konfigurationsfehler: ' . implode('; ', $configErrors));
            }
            $this->StopVentilation('ungültige Konfiguration');
            $this->VMG_MaintainTimer('ClimateTimer', 0);
            $this->VMG_MaintainTimer('DailyReset', 0);
            $this->VMG_MaintainStatus(self::IS_INVALIDCONFIG);
            return;
        }

        if ($this->ReadPropertyBoolean('module_disable')) {
            $this->StopVentilation('Instanz deaktiviert');
            $this->VMG_MaintainTimer('ClimateTimer', 0);
            $this->VMG_MaintainTimer('DailyReset', 0);
            $this->VMG_MaintainStatus(IS_INACTIVE);
            return;
        }

        foreach ($watchIDs as $id) {
            if ($this->VMG_VariableIsValid($id)) {
                $this->RegisterMessage($id, VM_UPDATE);
            }
        }

        $this->VMG_MaintainStatus(IS_ACTIVE);

        $interval = max(1, $this->ReadPropertyInteger('update_interval'));
        $this->VMG_MaintainTimer('ClimateTimer', $interval * 60 * 1000);

        if ($this->HasWindowConditions()) {
            $this->DailyReset(); // Tageswerte prüfen und Timer auf 0:00 Uhr stellen
        } else {
            $this->VMG_MaintainTimer('DailyReset', 0);
        }

        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->RestoreState();
            $this->CheckConditions();
        }
    }

    /** Links auf die Sensoren unter der Instanz (keine Kopien, echte Sensorwerte mit deren Profil und Archiv) */
    private function MaintainSensorLinks()
    {
        $show = $this->ReadPropertyBoolean('show_sensor_links');
        $groupCat = $this->GroupingActive() ? $this->GetDummy('DummySensors') : 0;
        $parent = $groupCat > 0 ? $groupCat : $this->InstanceID;
        $links = [
            'LinkIndoorTemperature'  => ['indoor_temp_varID', 'Raumtemperatur', -4],
            'LinkIndoorHumidity'     => ['indoor_hum_varID', 'Raumluftfeuchte', -3],
            'LinkOutsideTemperature' => ['outside_temp_varID', 'Außentemperatur', -2],
            'LinkOutsideHumidity'    => ['outside_hum_varID', 'Außenluftfeuchte', -1],
        ];
        foreach ($links as $ident => [$prop, $name, $pos]) {
            $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            if (($id === false || $id == 0) && $groupCat > 0) {
                $id = @IPS_GetObjectIDByIdent($ident, $groupCat);
            }
            if (($id === false || $id == 0)) {
                // Link liegt ggf. noch in der Dummy-Instanz (Gruppierung ausgeschaltet) oder im Ordner von Version 1.3
                foreach ([$this->GetDummy('DummySensors'), $this->GetOldGroupCategory('GroupSensors')] as $oldParent) {
                    if (($id === false || $id == 0) && $oldParent > 0) {
                        $id = @IPS_GetObjectIDByIdent($ident, $oldParent);
                    }
                }
            }
            $target = $this->ReadPropertyInteger($prop);
            if ($show && $this->VMG_VariableIsValid($target)) {
                if ($id !== false && $id > 0 && IPS_GetParent($id) != $parent) {
                    IPS_SetParent($id, $parent);
                }
                if ($id === false || $id == 0) {
                    $id = IPS_CreateLink();
                    IPS_SetParent($id, $parent);
                    IPS_SetIdent($id, $ident);
                    IPS_SetName($id, $name); // Name nur beim Anlegen, eigene Umbenennung bleibt erhalten
                    IPS_SetPosition($id, $pos);
                }
                if ((int) IPS_GetLink($id)['TargetID'] != $target) {
                    IPS_SetLinkTargetID($id, $target);
                }
            } elseif ($id !== false && $id > 0) {
                IPS_DeleteLink($id);
            }
        }
    }

    private function GetConditionVariableIDs(): array
    {
        $ids = [];
        $collect = function ($conditions) use (&$ids) {
            if (is_array($conditions) == false) {
                return;
            }
            foreach ($conditions as $condition) {
                foreach ($condition['rules']['variable'] ?? [] as $var) {
                    $id = (int) ($var['variableID'] ?? 0);
                    if ($this->VMG_VariableIsValid($id) && in_array($id, $ids) == false) {
                        $ids[] = $id;
                    }
                    if (($var['type'] ?? 0) == 1 /* Vergleich mit Variable */) {
                        $id = (int) ($var['value'] ?? 0);
                        if ($this->VMG_VariableIsValid($id) && in_array($id, $ids) == false) {
                            $ids[] = $id;
                        }
                    }
                }
            }
        };
        $collect($this->GetJsonProperty('open_conditions'));
        $collect($this->GetJsonProperty('tilt_conditions'));
        foreach ($this->GetJsonProperty('durations') as $duration) {
            $cond = $duration['condition'] ?? '';
            if (is_string($cond)) {
                $cond = @json_decode($cond, true);
            }
            $collect($cond);
        }
        return $ids;
    }

    private function InstallProfiles()
    {
        $this->VMG_MaintainProfile('VMG.YesNo', VARIABLETYPE_BOOLEAN, '', '', 0, 0, 0, 0, '', [
            ['Value' => false, 'Name' => 'Nein'],
            ['Value' => true, 'Name' => 'Ja'],
        ]);
        $this->VMG_MaintainProfile('VMG.ReduceHumidityPossible', VARIABLETYPE_BOOLEAN, '', '', 0, 0, 0, 0, 'Window', [
            ['Value' => false, 'Name' => 'Nein', 'Color' => 0xFF8000],
            ['Value' => true, 'Name' => 'Ja', 'Color' => 0x00A000],
        ]);
        $this->VMG_MaintainProfile('VMG.MinimumInsulation', VARIABLETYPE_BOOLEAN, '', '', 0, 0, 0, 0, 'Shutter', [
            ['Value' => false, 'Name' => 'nicht erfüllt', 'Color' => 0xE00000],
            ['Value' => true, 'Name' => 'erfüllt', 'Color' => 0x00A000],
        ]);
        $this->VMG_MaintainProfile('VMG.Alert', VARIABLETYPE_BOOLEAN, '', '', 0, 0, 0, 0, 'Warning', [
            ['Value' => false, 'Name' => 'Nein', 'Color' => 0x00A000],
            ['Value' => true, 'Name' => 'Aktiv', 'Color' => 0xFF6000],
        ]);
        $this->VMG_MaintainProfile('VMG.SensorStatus', VARIABLETYPE_INTEGER, '', '', 0, 2, 0, 0, 'Network', [
            ['Value' => self::SENSOR_OK, 'Name' => 'OK', 'Color' => 0x00A000],
            ['Value' => self::SENSOR_STALE, 'Name' => 'Keine Aktualisierung (Ausfall)', 'Color' => 0xFF6000],
            ['Value' => self::SENSOR_IMPLAUSIBLE, 'Name' => 'Unplausibler Wert', 'Color' => 0xE00000],
        ]);
        $this->VMG_MaintainProfile('VMG.Count', VARIABLETYPE_INTEGER, '', ' ×', 0, 20, 1, 0, 'Window');
        $this->VMG_MaintainProfile('VMG.VentilationStatus', VARIABLETYPE_INTEGER, '', '', 0, 2, 0, 0, 'Ok', [
            ['Value' => self::VENT_STATUS_NOT_NEEDED, 'Name' => 'Nicht nötig', 'Color' => 0x00A000],
            ['Value' => self::VENT_STATUS_PENDING, 'Name' => 'Noch offen', 'Color' => 0xFF8000],
            ['Value' => self::VENT_STATUS_DONE, 'Name' => 'Ja, ausreichend gelüftet', 'Color' => 0x00A000],
        ]);
        $this->VMG_MaintainProfile('VMG.Days', VARIABLETYPE_INTEGER, '', $this->Translate(' Tage'), 0, 7, 1, 0, 'Calendar');
        $this->VMG_MaintainProfile('VMG.ClosureState', VARIABLETYPE_INTEGER, '', '', 0, 2, 0, 0, 'Window', [
            ['Value' => self::CLOSURE_CLOSE, 'Name' => 'Geschlossen'],
            ['Value' => self::CLOSURE_TILT, 'Name' => 'Gekippt'],
            ['Value' => self::CLOSURE_OPEN, 'Name' => 'Offen'],
        ]);
        $this->VMG_MaintainProfile('VMG.MoldRisk', VARIABLETYPE_INTEGER, '', '', 0, 4, 0, 0, 'Warning', [
            ['Value' => self::RISK_NONE, 'Name' => 'Keins', 'Color' => 0x00A000],
            ['Value' => self::RISK_LOW, 'Name' => 'Gering', 'Color' => 0x9ACD32],
            ['Value' => self::RISK_ELEVATED, 'Name' => 'Erhöht', 'Color' => 0xFFC000],
            ['Value' => self::RISK_HIGH, 'Name' => 'Hoch', 'Color' => 0xFF6000],
            ['Value' => self::RISK_CONDENSATION, 'Name' => 'Tauwasser', 'Color' => 0xE00000],
        ]);
        $this->VMG_MaintainProfile('VMG.VentilationAdvice', VARIABLETYPE_INTEGER, '', '', 0, 5, 0, 0, 'Ventilation', [
            ['Value' => self::ADVICE_NONE, 'Name' => 'Nicht nötig', 'Color' => 0x00A000],
            ['Value' => self::ADVICE_RECOMMENDED, 'Name' => 'Lüften empfohlen', 'Color' => 0xFFC000],
            ['Value' => self::ADVICE_URGENT, 'Name' => 'Lüften dringend', 'Color' => 0xE00000],
            ['Value' => self::ADVICE_NOT_USEFUL, 'Name' => 'Lüften nicht sinnvoll (außen feuchter)', 'Color' => 0x808080],
            ['Value' => self::ADVICE_RUNNING, 'Name' => 'Fensterlüftung läuft', 'Color' => 0x3080FF],
            ['Value' => self::ADVICE_CLOSE, 'Name' => 'Fenster schließen', 'Color' => 0xFF6000],
        ]);

        // alle Float-Profile mit 2 Nachkommastellen
        $this->VMG_MaintainProfile('VMG.Temperature', VARIABLETYPE_FLOAT, '', ' °C', -30, 50, 0, 2, 'Temperature');
        $this->VMG_MaintainProfile('VMG.Dewpoint', VARIABLETYPE_FLOAT, '', ' °C', -30, 40, 0, 2, 'Drops');
        $this->VMG_MaintainProfile('VMG.Kelvin', VARIABLETYPE_FLOAT, '', ' K', -20, 20, 0, 2, 'Temperature');
        $this->VMG_MaintainProfile('VMG.Humidity', VARIABLETYPE_FLOAT, '', ' %', 0, 100, 0, 2, 'Drops');
        $this->VMG_MaintainProfile('VMG.AbsoluteHumidity', VARIABLETYPE_FLOAT, '', ' g/m³', 0, 30, 0, 2, 'Drops');
        $this->VMG_MaintainProfile('VMG.HumidityDifference', VARIABLETYPE_FLOAT, '', ' g/m³', -15, 15, 0, 2, 'Drops');
        $this->VMG_MaintainProfile('VMG.SpecificHumidity', VARIABLETYPE_FLOAT, '', ' g/kg', 0, 30, 0, 2, 'Drops');
        $this->VMG_MaintainProfile('VMG.Factor', VARIABLETYPE_FLOAT, '', '', 0, 1, 0, 2, 'Gauge');
        $this->VMG_MaintainProfile('VMG.Hours', VARIABLETYPE_FLOAT, '', ' h', 0, 168, 0, 2, 'Clock');
        $this->VMG_MaintainProfile('VMG.Minutes', VARIABLETYPE_FLOAT, '', ' min', 0, 60, 0, 2, 'Clock');
        $this->VMG_MaintainProfile('VMG.Power', VARIABLETYPE_FLOAT, '', ' W', 0, 5000, 0, 2, 'Flame');
        $this->VMG_MaintainProfile('VMG.Energy', VARIABLETYPE_FLOAT, '', ' kWh', 0, 100, 0, 2, 'Electricity');
    }

    private function MaintainVariables()
    {
        $hasWindows = $this->HasWindowConditions();
        $with_calculations = $this->ReadPropertyBoolean('with_calculations');
        $with_reduce_humidity = $this->ReadPropertyBoolean('with_reduce_humidity');
        $with_mold = $this->ReadPropertyBoolean('with_mold_protection');
        $with_advice = $this->ReadPropertyBoolean('with_advice');
        $with_energy = $this->ReadPropertyBoolean('with_energy');
        $monitoring_control = $this->ReadPropertyBoolean('monitoring_control');
        $notification_control = $this->ReadPropertyBoolean('notification_control');

        // ClosureState wird immer gepflegt, da Lüftungsempfehlung und Energieberechnung darauf zugreifen
        $this->VarMaintain('ClosureState', $this->Translate('Fensterzustand'), VARIABLETYPE_INTEGER, 'VMG.ClosureState', 1, true);
        $this->VarMaintain('TriggerTime', $this->Translate('Fenster geöffnet um'), VARIABLETYPE_INTEGER, '~UnixTimestamp', 2, $hasWindows);
        $this->VarMaintain('MonitorVentilation', $this->Translate('Lüftung überwachen'), VARIABLETYPE_BOOLEAN, '~Switch', 3, $monitoring_control);
        $this->VMG_MaintainAction('MonitorVentilation', $monitoring_control);
        $this->VarMaintain('SuspendNotification', $this->Translate('Benachrichtigung aussetzen'), VARIABLETYPE_BOOLEAN, 'VMG.YesNo', 4, $notification_control);
        $this->VMG_MaintainAction('SuspendNotification', $notification_control);

        $this->VarMaintain('VentilationsToday', 'Lüftungen heute', VARIABLETYPE_INTEGER, 'VMG.Count', 6, $hasWindows);
        $this->VarMaintain('LastVentilation', 'Letzte Lüftung (Beginn)', VARIABLETYPE_INTEGER, '~UnixTimestamp', 7, $hasWindows);
        $this->VarMaintain('LastVentilationDuration', 'Letzte Lüftung (Dauer)', VARIABLETYPE_FLOAT, 'VMG.Minutes', 8, $hasWindows);
        $this->VarMaintain('VentilationDurationToday', 'Lüftungsdauer heute', VARIABLETYPE_FLOAT, 'VMG.Minutes', 9, $hasWindows);
        $this->VarMaintain('VentilationSufficientToday', '', VARIABLETYPE_BOOLEAN, '', 0, false); // ersetzt durch VentilationStatusToday (v1.1.1)
        $this->VarMaintain('VentilationStatusToday', 'Heute ausreichend gelüftet', VARIABLETYPE_INTEGER, 'VMG.VentilationStatus', 14, $hasWindows);
        $this->VarMaintain('WindowOpenTooLong', 'Fenster zu lange offen', VARIABLETYPE_BOOLEAN, 'VMG.Alert', 15, $hasWindows && $this->ReadPropertyInteger('open_too_long') > 0);
        $this->VarMaintain('VentilationOverdue', 'Lange nicht gelüftet', VARIABLETYPE_BOOLEAN, 'VMG.Alert', 16, $hasWindows && $this->ReadPropertyInteger('overdue_hours') > 0);

        $this->VarMaintain('SensorStatus', $this->Translate('Sensorstatus'), VARIABLETYPE_INTEGER, 'VMG.SensorStatus', 5, true);
        $this->VarMaintain('HumidityPeak', $this->Translate('Feuchtespitze (z. B. Duschen) erkannt'), VARIABLETYPE_BOOLEAN, 'VMG.Alert', 13, $this->ReadPropertyBoolean('with_peak_detection'));
        $this->VarMaintain('VentilationAdvice', $this->Translate('Lüftungsempfehlung'), VARIABLETYPE_INTEGER, 'VMG.VentilationAdvice', 10, $with_advice);
        $this->VarMaintain('RecommendedVentilationDuration', $this->Translate('Empfohlene Stoßlüftungsdauer'), VARIABLETYPE_FLOAT, 'VMG.Minutes', 11, $with_advice);
        $this->VarMaintain('ReduceHumidityPossible', $this->Translate('Entfeuchten durch Lüften möglich'), VARIABLETYPE_BOOLEAN, 'VMG.ReduceHumidityPossible', 12, $with_reduce_humidity);

        $this->VarMaintain('RiskOfMold', $this->Translate('Schimmelrisiko'), VARIABLETYPE_INTEGER, 'VMG.MoldRisk', 20, $with_mold);
        $this->VarMaintain('WallTemperature', $this->Translate('Wandoberflächentemperatur (innen)'), VARIABLETYPE_FLOAT, 'VMG.Temperature', 21, $with_mold);
        $this->VarMaintain('WallSurfaceHumidity', $this->Translate('Relative Feuchte an der Wandoberfläche'), VARIABLETYPE_FLOAT, 'VMG.Humidity', 22, $with_mold);
        $this->VarMaintain('TF60', $this->Translate('TF60 (Oberflächentemperatur bei 60 % r. F.)'), VARIABLETYPE_FLOAT, 'VMG.Temperature', 23, $with_mold);
        $this->VarMaintain('TF70', $this->Translate('TF70 (Oberflächentemperatur bei 70 % r. F.)'), VARIABLETYPE_FLOAT, 'VMG.Temperature', 24, $with_mold);
        $this->VarMaintain('TF80', $this->Translate('TF80 (Oberflächentemperatur bei 80 % r. F., Schimmelgrenze)'), VARIABLETYPE_FLOAT, 'VMG.Temperature', 25, $with_mold);
        $this->VarMaintain('MoldSafetyMargin', $this->Translate('Sicherheitsabstand Wand zu TF80'), VARIABLETYPE_FLOAT, 'VMG.Kelvin', 26, $with_mold);
        $this->VarMaintain('MaxIndoorHumidity', $this->Translate('Max. Raumluftfeuchte (schimmelsicher)'), VARIABLETYPE_FLOAT, 'VMG.Humidity', 27, $with_mold);
        $this->VarMaintain('TemperatureFactor', $this->Translate('Temperaturfaktor fRsi'), VARIABLETYPE_FLOAT, 'VMG.Factor', 28, $with_mold);
        $this->VarMaintain('MinimumInsulation', $this->Translate('Mindestwärmeschutz DIN 4108-2 (fRsi >= 0,70)'), VARIABLETYPE_BOOLEAN, 'VMG.MinimumInsulation', 29, $with_mold);
        $this->VarMaintain('CriticalHours24h', $this->Translate('Kritische Stunden (24 h)'), VARIABLETYPE_FLOAT, 'VMG.Hours', 30, $with_mold);
        $this->VarMaintain('CriticalHours7d', $this->Translate('Kritische Stunden (7 Tage)'), VARIABLETYPE_FLOAT, 'VMG.Hours', 31, $with_mold);

        $this->VarMaintain('CriticalDays7d', $this->Translate('Tage mit kritischer Dauer (7 Tage)'), VARIABLETYPE_INTEGER, 'VMG.Days', 32, $with_mold);
        $this->VarMaintain('LongTermMoldWarning', $this->Translate('Langzeitwarnung Schimmel'), VARIABLETYPE_BOOLEAN, 'VMG.Alert', 33, $with_mold);

        $this->VarMaintain('IndoorDewpoint', $this->Translate('Taupunkt (innen)'), VARIABLETYPE_FLOAT, 'VMG.Dewpoint', 40, $with_calculations || $with_mold);
        $this->VarMaintain('IndoorAbsoluteHumidity', $this->Translate('Absolute Feuchte (innen)'), VARIABLETYPE_FLOAT, 'VMG.AbsoluteHumidity', 41, $with_calculations);
        $this->VarMaintain('IndoorSpecificHumidity', $this->Translate('Spezifische Feuchte (innen)'), VARIABLETYPE_FLOAT, 'VMG.SpecificHumidity', 42, $with_calculations);
        $this->VarMaintain('OutsideDewpoint', $this->Translate('Taupunkt (außen)'), VARIABLETYPE_FLOAT, 'VMG.Dewpoint', 43, $with_calculations);
        $this->VarMaintain('OutsideAbsoluteHumidity', $this->Translate('Absolute Feuchte (außen)'), VARIABLETYPE_FLOAT, 'VMG.AbsoluteHumidity', 44, $with_calculations);
        $this->VarMaintain('OutsideSpecificHumidity', $this->Translate('Spezifische Feuchte (außen)'), VARIABLETYPE_FLOAT, 'VMG.SpecificHumidity', 45, $with_calculations);
        $this->VarMaintain('HumidityDifference', $this->Translate('Trocknungspotenzial (absolute Feuchte innen - außen)'), VARIABLETYPE_FLOAT, 'VMG.HumidityDifference', 46, $with_calculations);

        $this->VarMaintain('HeatLossPower', $this->Translate('Lüftungswärmeverlust (aktuell)'), VARIABLETYPE_FLOAT, 'VMG.Power', 50, $with_energy);
        $this->VarMaintain('HeatLossEnergyVentilation', $this->Translate('Lüftungswärmeverlust (aktuelle/letzte Lüftung)'), VARIABLETYPE_FLOAT, 'VMG.Energy', 51, $with_energy);
        $this->VarMaintain('HeatLossEnergyToday', $this->Translate('Lüftungswärmeverlust (heute)'), VARIABLETYPE_FLOAT, 'VMG.Energy', 52, $with_energy);

        $this->VarMaintain('Protocol', 'Protokoll', VARIABLETYPE_STRING, '~HTMLBox', 90, $this->ReadPropertyBoolean('with_log'));

        // Bestehende Instanzen: Variablen, die noch den früheren englischen Standardnamen tragen, auf Deutsch umbenennen.
        // Vom Benutzer selbst vergebene Namen bleiben unverändert.
        $renames = [
            'ClosureState'                   => ['Window state', 'Fensterzustand'],
            'TriggerTime'                    => ['Window opened at', 'Fenster geöffnet um'],
            'MonitorVentilation'             => ['Monitor ventilation', 'Lüftung überwachen'],
            'SuspendNotification'            => ['Suspend notification', 'Benachrichtigung aussetzen'],
            'SensorStatus'                   => ['Sensor status', 'Sensorstatus'],
            'HumidityPeak'                   => ['Humidity peak (e.g. shower) detected', 'Feuchtespitze (z. B. Duschen) erkannt'],
            'VentilationAdvice'              => ['Ventilation advice', 'Lüftungsempfehlung'],
            'RecommendedVentilationDuration' => ['Recommended ventilation duration', 'Empfohlene Stoßlüftungsdauer'],
            'ReduceHumidityPossible'         => ['Reduce humidity possible', 'Entfeuchten durch Lüften möglich'],
            'RiskOfMold'                     => ['Risk of mold', 'Schimmelrisiko'],
            'WallTemperature'                => ['Wall surface temperature', 'Wandoberflächentemperatur (innen)'],
            'WallSurfaceHumidity'            => ['Relative humidity at wall surface', 'Relative Feuchte an der Wandoberfläche'],
            'TF60'                           => ['TF60 (surface temperature at 60 % RH)', 'TF60 (Oberflächentemperatur bei 60 % r. F.)'],
            'TF70'                           => ['TF70 (surface temperature at 70 % RH)', 'TF70 (Oberflächentemperatur bei 70 % r. F.)'],
            'TF80'                           => ['TF80 (surface temperature at 80 % RH, mold limit)', 'TF80 (Oberflächentemperatur bei 80 % r. F., Schimmelgrenze)'],
            'MoldSafetyMargin'               => ['Safety margin wall to TF80', 'Sicherheitsabstand Wand zu TF80'],
            'MaxIndoorHumidity'              => ['Maximum indoor humidity (mold-safe)', 'Max. Raumluftfeuchte (schimmelsicher)'],
            'TemperatureFactor'              => ['Temperature factor fRsi', 'Temperaturfaktor fRsi'],
            'MinimumInsulation'              => ['Minimum thermal insulation DIN 4108-2 (fRsi >= 0.70)', 'Mindestwärmeschutz DIN 4108-2 (fRsi >= 0,70)'],
            'CriticalHours24h'               => ['Critical hours (24 h)', 'Kritische Stunden (24 h)'],
            'CriticalHours7d'                => ['Critical hours (7 days)', 'Kritische Stunden (7 Tage)'],
            'CriticalDays7d'                 => ['Days with critical duration (7 days)', 'Tage mit kritischer Dauer (7 Tage)'],
            'LongTermMoldWarning'            => ['Long-term mold warning', 'Langzeitwarnung Schimmel'],
            'IndoorDewpoint'                 => ['Indoor dewpoint', 'Taupunkt (innen)'],
            'IndoorAbsoluteHumidity'         => ['Indoor absolute humidity', 'Absolute Feuchte (innen)'],
            'IndoorSpecificHumidity'         => ['Indoor specific humidity', 'Spezifische Feuchte (innen)'],
            'OutsideDewpoint'                => ['Outside dewpoint', 'Taupunkt (außen)'],
            'OutsideAbsoluteHumidity'        => ['Outside absolute humidity', 'Absolute Feuchte (außen)'],
            'OutsideSpecificHumidity'        => ['Outside specific humidity', 'Spezifische Feuchte (außen)'],
            'HumidityDifference'             => ['Drying potential (absolute humidity indoor - outside)', 'Trocknungspotenzial (absolute Feuchte innen - außen)'],
            'HeatLossPower'                  => ['Ventilation heat loss (current)', 'Lüftungswärmeverlust (aktuell)'],
            'HeatLossEnergyVentilation'      => ['Ventilation heat loss (current/last ventilation)', 'Lüftungswärmeverlust (aktuelle/letzte Lüftung)'],
            'HeatLossEnergyToday'            => ['Ventilation heat loss (today)', 'Lüftungswärmeverlust (heute)'],
        ];
        foreach ($renames as $ident => $names) {
            $id = $this->VarID($ident);
            if ($id && IPS_GetName($id) === $names[0]) {
                IPS_SetName($id, $names[1]);
            }
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Formular
    // ------------------------------------------------------------------------------------------------------------

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);

        $lowering_mode = $this->ReadPropertyInteger('lowering_mode');
        foreach ($this->LoweringFields() as $field) {
            $visible = $this->LoweringFieldIsVisible($lowering_mode, $field);
            $this->VMG_PatchFormElement($form['elements'], $field, function (&$e) use ($visible) {
                $e['visible'] = $visible;
            });
        }
        $wall_mode = $this->ReadPropertyInteger('wall_mode');
        foreach ($this->WallFields() as $field) {
            $visible = $this->WallFieldIsVisible($wall_mode, $field);
            $this->VMG_PatchFormElement($form['elements'], $field, function (&$e) use ($visible) {
                $e['visible'] = $visible;
            });
        }

        $isCustomRoom = $this->ReadPropertyInteger('room_type') == self::ROOM_CUSTOM;
        $this->VMG_PatchFormElement($form['elements'], 'indoor_hum_max', function (&$e) use ($isCustomRoom) {
            $e['visible'] = $isCustomRoom;
        });

        // aktuelle Kalibrierung anzeigen
        $info = $this->CalibrationInfoText();
        $this->VMG_PatchFormElement($form['actions'], 'calib_info', function (&$e) use ($info) {
            $e['caption'] = $info;
        });
        $calibOpen = $this->ReadPropertyInteger('wall_mode') == self::WALL_MODE_MEASURED && $this->GetJsonAttribute('calibration') == [];
        $this->VMG_PatchFormElement($form['actions'], 'calib_panel', function (&$e) use ($calibOpen) {
            $e['expanded'] = $calibOpen;
        });

        // berechnete Werte
        $rows = [];
        $values = $this->GetAllValues();
        foreach ($this->ValueDescriptions() as $key => $desc) {
            if (array_key_exists($key, $values) == false || $values[$key] === null) {
                continue;
            }
            $v = $values[$key];
            if (is_bool($v)) {
                $v = $this->Translate($v ? 'Ja' : 'Nein');
            } elseif (is_float($v)) {
                $v = number_format($v, 2, ',', '.');
            }
            $rows[] = ['name' => $this->Translate($desc[0]), 'value' => $v . $desc[1]];
        }
        $this->VMG_PatchFormElement($form['actions'], 'calculated_values', function (&$e) use ($rows) {
            $e['values'] = $rows;
            $e['rowCount'] = max(1, count($rows));
        });

        // gesicherte Solltemperaturen
        $rows = [];
        $jstate = $this->GetJsonAttribute('state');
        foreach ($this->GetJsonProperty('lowering_targets') as $target) {
            $id = (int) ($target['varID'] ?? 0);
            if ($this->VMG_VariableIsValid($id) == false) {
                continue;
            }
            $rows[] = [
                'name'    => IPS_GetLocation($id),
                'current' => (string) GetValue($id),
                'saved'   => isset($jstate['save'][$id]) ? (string) $jstate['save'][$id] : '',
            ];
        }
        $this->VMG_PatchFormElement($form['actions'], 'temperature_values', function (&$e) use ($rows) {
            $e['values'] = $rows;
            $e['rowCount'] = max(1, count($rows));
            $e['visible'] = $rows != [];
        });

        // Aktivitäten
        $rows = [];
        foreach ($this->GetJsonAttribute('activity') as $a) {
            $rows[] = ['ts' => date('d.m.Y H:i:s', (int) $a['ts']), 'msg' => $a['msg']];
        }
        $this->VMG_PatchFormElement($form['actions'], 'activity', function (&$e) use ($rows) {
            $e['values'] = $rows;
        });

        // Konfigurationsfehler anzeigen
        $errors = $this->CheckModuleConfiguration();
        if ($errors != []) {
            $items = [];
            foreach ($errors as $err) {
                $items[] = ['type' => 'Label', 'caption' => $err];
            }
            array_unshift($form['elements'], [
                'type'     => 'ExpansionPanel',
                'caption'  => 'Konfigurationsfehler',
                'expanded' => true,
                'items'    => $items,
            ]);
        }

        return json_encode($form);
    }

    private function ValueDescriptions(): array
    {
        return [
            'OutsideTemperature'             => ['Außentemperatur', ' °C'],
            'OutsideHumidity'                => ['Relative Luftfeuchte (außen)', ' %'],
            'OutsideDewpoint'                => ['Taupunkt (außen)', ' °C'],
            'OutsideAbsoluteHumidity'        => ['Absolute Feuchte (außen)', ' g/m³'],
            'OutsideSpecificHumidity'        => ['Spezifische Feuchte (außen)', ' g/kg'],
            'OutsideTemperatureSmoothed'     => ['Außentemperatur geglättet (Wandmodell)', ' °C'],
            'IndoorTemperature'              => ['Raumtemperatur (innen)', ' °C'],
            'IndoorHumidity'                 => ['Relative Luftfeuchte (innen)', ' %'],
            'IndoorDewpoint'                 => ['Taupunkt (innen)', ' °C'],
            'IndoorAbsoluteHumidity'         => ['Absolute Feuchte (innen)', ' g/m³'],
            'IndoorSpecificHumidity'         => ['Spezifische Feuchte (innen)', ' g/kg'],
            'HumidityDifference'             => ['Trocknungspotenzial (absolute Feuchte innen - außen)', ' g/m³'],
            'AirPressure'                    => ['Luftdruck', ' hPa'],
            'TemperatureFactor'              => ['Temperaturfaktor fRsi', ''],
            'WallRsi'                        => ['Wärmeübergangswiderstand innen Rsi', ' m²K/W'],
            'WallTemperature'                => ['Wandoberflächentemperatur (innen)', ' °C'],
            'WallSurfaceHumidity'            => ['Relative Feuchte an der Wandoberfläche', ' %'],
            'TF60'                           => ['TF60 (Oberflächentemperatur bei 60 % r. F.)', ' °C'],
            'TF70'                           => ['TF70 (Oberflächentemperatur bei 70 % r. F.)', ' °C'],
            'TF80'                           => ['TF80 (Oberflächentemperatur bei 80 % r. F., Schimmelgrenze)', ' °C'],
            'MoldSafetyMargin'               => ['Sicherheitsabstand Wand zu TF80', ' K'],
            'MaxIndoorHumidity'              => ['Max. Raumluftfeuchte (schimmelsicher)', ' %'],
            'ReduceHumidityPossible'         => ['Entfeuchten durch Lüften möglich', ''],
            'RecommendedVentilationDuration' => ['Empfohlene Stoßlüftungsdauer', ' min'],
            'HeatLossPower'                  => ['Lüftungswärmeverlust (aktuell)', ' W'],
            'RoomVolume'                     => ['Raumvolumen', ' m³'],
            'CriticalDays7d'                 => ['Tage mit kritischer Dauer (7 Tage)', ''],
            'HumidityPeak'                   => ['Feuchtespitze (z. B. Duschen) erkannt', ''],
            'SensorProblems'                 => ['Sensorprobleme', ''],
        ];
    }

    private function LoweringFields(): array
    {
        return ['lowering_temperature', 'lowering_temp_change', 'lowering_trigger', 'lowering_scriptID'];
    }

    private function LoweringFieldIsVisible(int $mode, string $field): bool
    {
        $map = [
            self::LOWERING_MODE_TEMP    => ['lowering_temperature', 'lowering_temp_change'],
            self::LOWERING_MODE_TRIGGER => ['lowering_trigger'],
            self::LOWERING_MODE_SCRIPT  => ['lowering_scriptID'],
        ];
        return in_array($field, $map[$mode] ?? []);
    }

    private function WallFields(): array
    {
        return ['wall_u_value', 'thermal_resistance', 'wall_frsi', 'wall_temp_varID', 'wall_situation', 'wall_rsi', 'calib_spot'];
    }

    private function WallFieldIsVisible(int $mode, string $field, ?int $situation = null): bool
    {
        if ($field == 'wall_rsi') {
            $situation ??= $this->ReadPropertyInteger('wall_situation');
            return in_array($mode, [self::WALL_MODE_U, self::WALL_MODE_RT, self::WALL_MODE_MEASURED]) && $situation == self::WALL_SITUATION_CUSTOM;
        }
        $map = [
            self::WALL_MODE_U      => ['wall_u_value', 'wall_situation'],
            self::WALL_MODE_RT     => ['thermal_resistance', 'wall_situation'],
            self::WALL_MODE_FRSI   => ['wall_frsi'],
            self::WALL_MODE_SENSOR => ['wall_temp_varID'],
            self::WALL_MODE_MEASURED => ['wall_situation', 'calib_spot'],
        ];
        return in_array($field, $map[$mode] ?? []);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Aktionen
    // ------------------------------------------------------------------------------------------------------------

    public function RequestAction($ident, $value)
    {
        switch ($ident) {
            case 'CheckConditions':
                $this->CheckConditions();
                return;
            case 'CheckTimer':
                $this->CheckTimer();
                return;
            case 'UpdateClimate':
                $this->UpdateClimate();
                return;
            case 'DailyReset':
                $this->DailyReset();
                return;
            case 'RestoreState':
                $this->RestoreState();
                $this->CheckConditions();
                return;
            case 'StopVentilation':
                $this->StopVentilation('Instanz deaktiviert');
                return;
            case 'UpdateFormLowering':
                foreach ($this->LoweringFields() as $field) {
                    $this->UpdateFormField($field, 'visible', $this->LoweringFieldIsVisible((int) $value, $field));
                }
                return;
            case 'UpdateFormWall':
                foreach ($this->WallFields() as $field) {
                    $this->UpdateFormField($field, 'visible', $this->WallFieldIsVisible((int) $value, $field));
                }
                return;
            case 'UpdateFormRoom':
                $this->UpdateFormField('indoor_hum_max', 'visible', (int) $value == self::ROOM_CUSTOM);
                return;
            case 'UpdateFormSituation':
                $mode = $this->ReadPropertyInteger('wall_mode');
                $this->UpdateFormField('wall_rsi', 'visible', in_array($mode, [self::WALL_MODE_U, self::WALL_MODE_RT, self::WALL_MODE_MEASURED]) && (int) $value == self::WALL_SITUATION_CUSTOM);
                return;
            case 'TestAnnouncement':
                $v = $this->GetAllValues();
                $ok = $this->Speak($this->BuildSpeechText($this->ReadPropertyString('tts_text_done'), $v, 0), true);
                $this->VMG_PopupMessage($ok ? $this->Translate('Testansage gesendet') : $this->Translate('Testansage fehlgeschlagen (Echo Remote installiert? Echo-Geräte ausgewählt? Vorher Änderungen übernehmen.)'));
                return;
            case 'ApplyCalibration':
                $this->ApplyCalibration((float) $value);
                return;
            case 'ClearCalibration':
                $this->WriteAttributeString('calibration', json_encode([]));
                $this->VMG_AddModuleActivity('Wandkalibrierung gelöscht');
                $this->UpdateFormField('calib_info', 'caption', $this->CalibrationInfoText());
                IPS_ApplyChanges($this->InstanceID);
                return;
            case 'MaintainGroups':
                $this->MaintainVariables();
                $this->MaintainGroups();
                return;
            case 'ClearProtocol':
                $this->WriteAttributeString('protocol', json_encode([]));
                $this->RenderProtocol([]);
                $this->VMG_AddModuleActivity('Protokoll geleert');
                return;
            case 'ResetStatistics':
                $this->WriteAttributeString('climate', json_encode([]));
                $this->VMG_AddModuleActivity('Statistik zurückgesetzt');
                $this->UpdateClimate();
                return;
        }

        if ($this->GetStatus() == IS_INACTIVE) {
            $this->SendDebug(__FUNCTION__, 'instance inactive => skip ' . $ident, 0);
            return;
        }

        switch ($ident) {
            case 'MonitorVentilation':
                if ((bool) $this->VarGet($ident) != (bool) $value) {
                    $this->Log('control', 'Lüftung überwachen: ' . ($value ? 'Ein' : 'Aus') . $this->TriggerSourceText());
                }
                $this->VarSet($ident, (bool) $value);
                $this->CheckConditions();
                break;
            case 'SuspendNotification':
                if ((bool) $this->VarGet($ident) != (bool) $value) {
                    $this->Log('control', 'Benachrichtigung aussetzen: ' . ($value ? 'Ja' : 'Nein') . $this->TriggerSourceText());
                }
                $this->VarSet($ident, (bool) $value);
                break;
            default:
                $this->SendDebug(__FUNCTION__, 'invalid ident ' . $ident, 0);
                break;
        }
    }

    /**
     * Kalibrierung per sporadischer Thermometer-Messung:
     * gemessene Wandoberflächentemperatur + aktuelle Innen-/Außentemperatur der Sensoren
     *   -> Temperaturfaktor f = (theta_si - theta_e) / (theta_i - theta_e) der Messstelle
     *   -> Wärmedurchlasswiderstand der Wand R = Rsi,Messstelle / (1 - f) - Rsi,Messstelle - Rse
     * Das Modul rechnet danach mit diesem R und der gewählten Situation vor der Wand (Rsi).
     */
    private function ApplyCalibration(float $tsi)
    {
        $ti = $this->ReadFloatVar('indoor_temp_varID');
        $te = $this->ReadFloatVar('outside_temp_varID');
        if ($ti === null || $te === null) {
            $this->VMG_PopupMessage($this->Translate('Für die Kalibrierung werden Innen- und Außentemperatursensor benötigt'));
            return;
        }
        // bei aktivierter Glättung die geglättete Außentemperatur verwenden (Wandträgheit)
        $c = $this->GetJsonAttribute('climate');
        if ($this->ReadPropertyFloat('outside_temp_smoothing') > 0 && isset($c['teSmooth'])) {
            $te = (float) $c['teSmooth'];
        }
        $delta = $ti - $te;
        if ($delta < self::CALIB_MIN_DELTA) {
            $this->VMG_PopupMessage($this->VMG_TranslateFormat('Messung nicht übernommen: Die Temperaturdifferenz innen/außen beträgt nur {d} K, nötig sind mindestens {min} K (besser {good} K). Bitte an einem kalten Tag messen.', [
                '{d}'    => number_format($delta, 2, ',', ''),
                '{min}'  => number_format(self::CALIB_MIN_DELTA, 0),
                '{good}' => number_format(self::CALIB_GOOD_DELTA, 0),
            ]));
            return;
        }
        if ($tsi <= $te || $tsi >= $ti) {
            $this->VMG_PopupMessage($this->Translate('Messung nicht übernommen: Die Wandtemperatur muss zwischen Außen- und Innentemperatur liegen'));
            return;
        }
        $f = ($tsi - $te) / $delta;
        $rsiSpot = $this->ReadPropertyInteger('calib_spot') == self::WALL_SITUATION_DIN ? 0.25 : VMGBuildingPhysics::RSI_STANDARD;
        $r = $rsiSpot / (1 - $f) - $rsiSpot - VMGBuildingPhysics::RSE_STANDARD;
        if ($r <= 0) {
            $this->VMG_PopupMessage($this->Translate('Messung nicht übernommen: Die gemessene Wandtemperatur ist unplausibel niedrig (Emissionsgrad 0,95, Messstelle, Sonne/Heizung prüfen)'));
            return;
        }
        $u = 1 / ($r + VMGBuildingPhysics::RSI_STANDARD + VMGBuildingPhysics::RSE_STANDARD);
        $cal = [
            'ts'  => time(),
            'ti'  => $ti,
            'te'  => $te,
            'tsi' => $tsi,
            'f'   => $f,
            'R'   => $r,
            'U'   => $u,
            'rsi' => $rsiSpot,
        ];
        $this->WriteAttributeString('calibration', json_encode($cal));

        $msg = $this->CalibrationInfoText();
        if ($delta < self::CALIB_GOOD_DELTA) {
            $msg .= "\n" . $this->VMG_TranslateFormat('Hinweis: Temperaturdifferenz nur {d} K, die Genauigkeit ist eingeschränkt. Messung an einem kälteren Tag wiederholen.', ['{d}' => number_format($delta, 2, ',', '')]);
        }
        if ($this->ReadPropertyInteger('wall_mode') != self::WALL_MODE_MEASURED) {
            $msg .= "\n" . $this->Translate('Um die Messung zu nutzen, das Wandmodell auf "Messung (Kalibrierung mit Thermometer)" stellen.');
        }
        $this->VMG_AddModuleActivity('Wandkalibrierung: ' . str_replace("\n", ' ', $msg));
        $this->UpdateFormField('calib_info', 'caption', $this->CalibrationInfoText());
        $this->VMG_PopupMessage($msg);
        IPS_ApplyChanges($this->InstanceID);
    }

    private function CalibrationInfoText(): string
    {
        $cal = $this->GetJsonAttribute('calibration');
        if ($cal == []) {
            return $this->Translate('Noch keine Messung übernommen.');
        }
        return $this->VMG_TranslateFormat('Messung vom {date}: Wand {tsi} °C bei innen {ti} °C / außen {te} °C -> Temperaturfaktor {f}, U-Wert ca. {u} W/m²K', [
            '{date}' => date('d.m.Y H:i', (int) $cal['ts']),
            '{tsi}'  => number_format((float) $cal['tsi'], 2, ',', ''),
            '{ti}'   => number_format((float) $cal['ti'], 2, ',', ''),
            '{te}'   => number_format((float) $cal['te'], 2, ',', ''),
            '{f}'    => number_format((float) $cal['f'], 2, ',', ''),
            '{u}'    => number_format((float) $cal['U'], 2, ',', ''),
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Fensterüberwachung / Temperaturabsenkung (aus VentilationMonitoring übernommen)
    // ------------------------------------------------------------------------------------------------------------

    private function IsOperational(): bool
    {
        return $this->GetStatus() == IS_ACTIVE;
    }

    private function SetCheckTimer(int $sec, array &$jstate)
    {
        if ($sec > 0) {
            $jstate['due'] = time() + $sec;
        } else {
            unset($jstate['due']);
        }
        $this->VMG_MaintainTimer('CheckTimer', $sec * 1000);
    }

    private function IsVentilationPhase(array $jstate): bool
    {
        return in_array($jstate['step'] ?? 'inactive', ['delay', 'lowered', 'notified']);
    }

    private function RestoreState()
    {
        if ($this->IsOperational() == false) {
            return;
        }
        if (IPS_SemaphoreEnter($this->SemaphoreID, self::SEMAPHORE_TIMEOUT) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to lock semaphore', 0);
            return;
        }
        $jstate = $this->GetJsonAttribute('state');
        if ($this->VarGet('ClosureState') != self::CLOSURE_CLOSE && $this->IsVentilationPhase($jstate)) {
            if ($jstate['step'] != 'delay') {
                $this->MonitorTemperature(true);
            }
            $due = (int) ($jstate['due'] ?? 0);
            if ($due > 0) {
                $sec = max($due - time(), 1);
                $this->VMG_MaintainTimer('CheckTimer', $sec * 1000);
                $msg = 'Lüftungsphase wiederhergestellt (Schritt=' . $jstate['step'] . '), Timer in ' . $sec . ' s';
            } else {
                $msg = 'Lüftungsphase wiederhergestellt (Schritt=' . $jstate['step'] . '), kein Timer';
            }
            $this->SendDebug(__FUNCTION__, $msg, 0);
            $this->VMG_AddModuleActivity($msg);
        }
        IPS_SemaphoreLeave($this->SemaphoreID);
    }

    private function StopVentilation(string $reason)
    {
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        if (IPS_SemaphoreEnter($this->SemaphoreID, self::SEMAPHORE_TIMEOUT) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to lock semaphore', 0);
            return;
        }
        $jstate = $this->GetJsonAttribute('state');
        if ($this->IsVentilationPhase($jstate) || $this->GetTimerInterval('CheckTimer') > 0) {
            $this->MonitorTemperature(false);
            $this->AdjustTemperature(false, $jstate);
            $jstate['duration'] = 0;
            $this->SetCheckTimer(0, $jstate);
            $this->WriteAttributeString('state', json_encode($jstate));
            if ($this->VarID('TriggerTime')) {
                $this->VarSet('TriggerTime', 0);
            }
            $msg = $reason . ' => Lüftungsphase beendet';
            $this->SendDebug(__FUNCTION__, $msg, 0);
            $this->VMG_AddModuleActivity($msg);
        }
        IPS_SemaphoreLeave($this->SemaphoreID);
    }

    private function MonitorTemperature(bool $enable)
    {
        if ($this->ReadPropertyInteger('lowering_mode') != self::LOWERING_MODE_TEMP) {
            return;
        }
        foreach ($this->GetJsonProperty('lowering_targets') as $target) {
            $id = (int) ($target['varID'] ?? 0);
            if ($this->VMG_VariableIsValid($id)) {
                if ($enable) {
                    $this->RegisterMessage($id, VM_UPDATE);
                } else {
                    $this->UnregisterMessage($id, VM_UPDATE);
                }
            }
        }
    }

    private function GetLoweringTemperature(): float
    {
        $id = $this->ReadPropertyInteger('lowering_temp_varID');
        return $this->VMG_VariableIsValid($id) ? (float) GetValue($id) : $this->ReadPropertyFloat('lowering_temp_value');
    }

    private function RunLoweringScript(bool $lower, array $save): array
    {
        $scriptID = $this->ReadPropertyInteger('lowering_scriptID');
        if ($this->VMG_IsValidID($scriptID) == false || IPS_ScriptExists($scriptID) == false) {
            $this->Log('error', 'Temperaturabsenkung: Skript ' . $scriptID . ' existiert nicht');
            return $save;
        }
        $params = [
            'lower'      => $lower,
            'save'       => json_encode($save),
            'instanceID' => $this->InstanceID,
        ];
        $r = @IPS_RunScriptWaitEx($scriptID, $params);
        $this->SendDebug(__FUNCTION__, 'IPS_RunScriptWaitEx(' . $scriptID . ') => ' . print_r($r, true), 0);
        if ($this->OutputHasError($r)) {
            $this->Log('error', 'Skript für Temperaturabsenkung meldet einen Fehler: ' . $this->ShortText((string) $r));
        }
        if (is_string($r) && $r != '') {
            $j = @json_decode($r, true);
            if (is_array($j) && isset($j['save']) && is_array($j['save'])) {
                $save = $j['save'];
            }
        }
        return $save;
    }

    private function AdjustTemperature(bool $lower, array &$jstate)
    {
        $lowering_mode = $this->ReadPropertyInteger('lowering_mode');
        $targets = $this->GetJsonProperty('lowering_targets');

        if ($lower) {
            $save = [];
            foreach ($targets as $target) {
                $id = (int) ($target['varID'] ?? 0);
                if ($this->VMG_VariableIsValid($id)) {
                    $save[$id] = GetValue($id);
                }
            }
            switch ($lowering_mode) {
                case self::LOWERING_MODE_TEMP:
                    $val = $this->GetLoweringTemperature();
                    foreach (array_keys($save) as $id) {
                        if ((float) GetValue($id) != $val) {
                            $r = @RequestAction($id, $val);
                            $this->SendDebug(__FUNCTION__, 'RequestAction(' . $id . ', ' . $val . ') => ' . $this->VMG_bool2str($r), 0);
                            if ($r === false) {
                                $this->Log('error', 'Solltemperatur von „' . IPS_GetName($id) . '“ konnte nicht gesetzt werden');
                            }
                        }
                    }
                    if ($save != []) {
                        $this->Log('control', 'Temperaturabsenkung gestartet: Solltemperatur ' . $this->Num((float) $val, 1) . ' °C (' . count($save) . (count($save) == 1 ? ' Thermostat)' : ' Thermostate)'));
                    }
                    break;
                case self::LOWERING_MODE_TRIGGER:
                    $val = $this->ReadPropertyInteger('lowering_trigger');
                    foreach (array_keys($save) as $id) {
                        $r = @RequestAction($id, $val);
                        $this->SendDebug(__FUNCTION__, 'RequestAction(' . $id . ', ' . $val . ') => ' . $this->VMG_bool2str($r), 0);
                        if ($r === false) {
                            $this->Log('error', 'Absenkung für „' . IPS_GetName($id) . '“ konnte nicht ausgelöst werden');
                        }
                    }
                    if ($save != []) {
                        $this->Log('control', 'Temperaturabsenkung gestartet (Auslösewert ' . $val . ')');
                    }
                    break;
                case self::LOWERING_MODE_SCRIPT:
                    $save = $this->RunLoweringScript(true, $save);
                    $this->Log('control', 'Temperaturabsenkung per Skript gestartet');
                    break;
            }
            $jstate['save'] = $save;
            $jstate['step'] = 'lowered';
            $jstate['repetition'] = 0;
        } else {
            $save = $jstate['save'] ?? [];
            $wasLowered = in_array($jstate['step'] ?? 'inactive', ['lowered', 'notified']);
            if ($wasLowered && ($save != [] || $lowering_mode == self::LOWERING_MODE_SCRIPT)) {
                $this->Log('control', 'Temperaturabsenkung beendet, Solltemperaturen wiederhergestellt');
            }
            switch ($lowering_mode) {
                case self::LOWERING_MODE_TEMP:
                case self::LOWERING_MODE_TRIGGER:
                    foreach ($save as $id => $val) {
                        $id = (int) $id;
                        if ($this->VMG_VariableIsValid($id) && GetValue($id) != $val) {
                            $r = @RequestAction($id, $val);
                            $this->SendDebug(__FUNCTION__, 'RequestAction(' . $id . ', ' . $val . ') => ' . $this->VMG_bool2str($r), 0);
                            if ($r === false) {
                                $this->Log('error', 'Solltemperatur von „' . IPS_GetName($id) . '“ konnte nicht zurückgesetzt werden');
                            }
                        }
                    }
                    break;
                case self::LOWERING_MODE_SCRIPT:
                    $this->RunLoweringScript(false, $save);
                    break;
            }
            $jstate['save'] = [];
            $jstate['step'] = 'inactive';
        }
    }

    private function GetDelaySeconds(): int
    {
        $id = $this->ReadPropertyInteger('delay_varID');
        $tval = $this->VMG_VariableIsValid($id) ? (int) GetValue($id) : $this->ReadPropertyInteger('delay_value');
        return $tval > 0 ? $this->CalcByTimeunit($this->ReadPropertyInteger('delay_timeunit'), $tval) : 0;
    }

    private function CheckConditions()
    {
        if ($this->IsOperational() == false) {
            return;
        }

        if ($this->HasWindowConditions()) {
            $this->CheckWindowConditions();
        }

        $this->UpdateClimate();
    }

    private function CheckWindowConditions()
    {
        if (IPS_SemaphoreEnter($this->SemaphoreID, self::SEMAPHORE_TIMEOUT) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to lock semaphore', 0);
            return;
        }

        $is_open = false;
        $is_tilt = false;
        $conditionS = '';
        if ($this->ConditionIsDefined('open_conditions')) {
            $is_open = IPS_IsConditionPassing($this->ReadPropertyString('open_conditions'));
            $conditionS .= 'Bedingung offen ' . ($is_open ? 'erfüllt' : 'nicht erfüllt');
        } else {
            $conditionS .= 'keine Bedingung offen';
        }
        if ($this->ConditionIsDefined('tilt_conditions')) {
            $is_tilt = IPS_IsConditionPassing($this->ReadPropertyString('tilt_conditions'));
            $conditionS .= ', Bedingung gekippt ' . ($is_tilt ? 'erfüllt' : 'nicht erfüllt');
        } else {
            $conditionS .= ', keine Bedingung gekippt';
        }
        $closureState = $is_open ? self::CLOSURE_OPEN : ($is_tilt ? self::CLOSURE_TILT : self::CLOSURE_CLOSE);
        // Werte der Fensterkontakte für das Aktivitätsprotokoll (Fehlersuche bei falscher Bedingung)
        $vals = [];
        foreach ($this->GetConditionVariableIDs() as $cid) {
            $vals[] = IPS_GetName($cid) . ' (' . $cid . ')=' . (string) @GetValueFormatted($cid) . ' [' . var_export(GetValue($cid), true) . ']';
        }
        if ($vals != []) {
            $conditionS .= ' {' . implode(', ', $vals) . '}';
        }

        $oldClosureState = $this->VarGet('ClosureState');
        $oldTriggerTime = $this->VarGet('TriggerTime');
        $jstate = $this->GetJsonAttribute('state');

        $loweringEnabled = $this->ReadPropertyBoolean('monitoring_control') ? (bool) $this->VarGet('MonitorVentilation') : true;
        $outsideID = $this->ReadPropertyInteger('outside_temp_varID');
        if ($this->VMG_VariableIsValid($outsideID) && $this->ReadPropertyFloat('heating_limit') < (float) GetValue($outsideID)) {
            $loweringEnabled = false;
        }

        $msg = '';
        if ($loweringEnabled) {
            if ($closureState != $oldClosureState || ($oldTriggerTime == 0 && $closureState != self::CLOSURE_CLOSE)) {
                $oldS = $this->VMG_GetValueFormattedByIdent('ClosureState');
                $this->VarSet('ClosureState', $closureState);
                $this->VarSet('TriggerTime', $closureState == self::CLOSURE_CLOSE ? 0 : time());
                $conditionS .= ': Zustand=' . $this->VMG_GetValueFormattedByIdent('ClosureState') . ' (vorher=' . $oldS . ')';

                if ($closureState != self::CLOSURE_CLOSE) {
                    if ($this->IsVentilationPhase($jstate)) {
                        // Wechsel offen <-> gekippt während laufender Lüftung: Phase fortsetzen
                        $msg = $conditionS . ', Lüftungsphase läuft weiter';
                    } else {
                        $delay = $this->GetDelaySeconds();
                        if ($delay > 0) {
                            $msg = $conditionS . ', Start mit Verzögerung von ' . $delay . ' s';
                            $jstate['step'] = 'delay';
                            $jstate['duration'] = 0;
                            $this->SetCheckTimer($delay, $jstate);
                        } else {
                            $duration = $this->CalcDuration();
                            $msg = $conditionS . ', Lüftungsphase gestartet' . ($duration > 0 ? ' (Dauer ' . $duration . ' s)' : ' (ohne Dauer)');
                            $jstate['duration'] = $duration;
                            $this->AdjustTemperature(true, $jstate);
                            $this->SetCheckTimer($duration, $jstate);
                            $this->MonitorTemperature(true);
                        }
                        $this->WriteAttributeString('state', json_encode($jstate));
                    }
                } else {
                    if (($jstate['step'] ?? 'inactive') != 'inactive') {
                        $msg = $conditionS . ' => Lüftungsphase beenden';
                        $jstate['duration'] = 0;
                        $this->MonitorTemperature(false);
                        $this->AdjustTemperature(false, $jstate);
                        $this->SetCheckTimer(0, $jstate);
                        $this->WriteAttributeString('state', json_encode($jstate));
                    } else {
                        $msg = $conditionS . ' => kein Timer';
                        $this->VMG_MaintainTimer('CheckTimer', 0);
                    }
                }
            } elseif ($closureState != self::CLOSURE_CLOSE && ($jstate['step'] ?? '') != 'delay') {
                $this->HandleSetpointChange($jstate);
            }
        } else {
            $this->VarSet('ClosureState', $closureState);
            if ($oldTriggerTime) {
                $msg = $conditionS . ', Überwachung deaktiviert => Lüftungsphase beenden';
                $this->VarSet('TriggerTime', 0);
                $this->MonitorTemperature(false);
                $this->AdjustTemperature(false, $jstate);
                $jstate['duration'] = 0;
                $this->SetCheckTimer(0, $jstate);
                $this->WriteAttributeString('state', json_encode($jstate));
            }
        }

        IPS_SemaphoreLeave($this->SemaphoreID);

        if ($msg != '') {
            $this->SendDebug(__FUNCTION__, $msg, 0);
            $this->VMG_AddModuleActivity($msg);
        }

        $this->TrackVentilation($closureState);
    }

    /** Solltemperatur wurde während der Absenkung von außen geändert */
    private function HandleSetpointChange(array &$jstate)
    {
        if ($this->ReadPropertyInteger('lowering_mode') != self::LOWERING_MODE_TEMP) {
            return;
        }
        $val = $this->GetLoweringTemperature();
        $changed = [];
        foreach ($this->GetJsonProperty('lowering_targets') as $target) {
            $id = (int) ($target['varID'] ?? 0);
            if ($this->VMG_VariableIsValid($id) && (float) GetValue($id) != $val) {
                $changed[] = $id;
            }
        }
        if ($changed == []) {
            return;
        }
        switch ($this->ReadPropertyInteger('lowering_temp_change')) {
            case self::TEMP_CHANGE_KEEP:
                $this->MonitorTemperature(false);
                foreach ($changed as $id) {
                    $jstate['save'][$id] = GetValue($id);
                    @RequestAction($id, $val);
                }
                $this->WriteAttributeString('state', json_encode($jstate));
                $this->MonitorTemperature(true);
                $this->VMG_AddModuleActivity('Solltemperatur geändert (' . implode(',', $changed) . ') => Absenkung beibehalten, gesicherte Werte angepasst');
                $this->Log('control', 'Solltemperatur während der Absenkung geändert: Absenkung bleibt, neuer Wert wird nach dem Lüften gesetzt');
                break;
            case self::TEMP_CHANGE_STOP:
                foreach ($changed as $id) {
                    $jstate['save'][$id] = GetValue($id);
                }
                $this->MonitorTemperature(false);
                $this->AdjustTemperature(false, $jstate);
                $jstate['duration'] = 0;
                $this->SetCheckTimer(0, $jstate);
                $this->WriteAttributeString('state', json_encode($jstate));
                $this->VMG_AddModuleActivity('Solltemperatur geändert (' . implode(',', $changed) . ') => Absenkung beendet');
                $this->Log('control', 'Solltemperatur während der Absenkung geändert: Absenkung beendet');
                break;
            case self::TEMP_CHANGE_IGNORE:
                break;
        }
    }

    private function CheckTimer()
    {
        if ($this->IsOperational() == false) {
            $this->VMG_MaintainTimer('CheckTimer', 0);
            return;
        }
        if (IPS_SemaphoreEnter($this->SemaphoreID, self::SEMAPHORE_TIMEOUT) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to lock semaphore', 0);
            return;
        }

        $jstate = $this->GetJsonAttribute('state');
        // Benachrichtigungen erst nach Verlassen der Semaphore ausführen
        $notifications = [];
        $duration = $this->CalcDuration();
        $closureState = $this->VarGet('ClosureState');
        $msg = 'Zustand=' . $this->VMG_GetValueFormattedByIdent('ClosureState');

        if ($closureState != self::CLOSURE_CLOSE) {
            $step = $jstate['step'] ?? '';
            if ($step == '' || $step == 'delay' || $step == 'inactive') {
                if ($step == 'delay') {
                    $delay = $this->GetDelaySeconds();
                    if ($duration > $delay) {
                        $duration -= $delay;
                    }
                }
                $msg .= ', Lüftungsphase gestartet' . ($duration > 0 ? ' (Dauer ' . $duration . ' s)' : ' (ohne Dauer)');
                $this->AdjustTemperature(true, $jstate);
                $jstate['duration'] = $duration;
                $this->SetCheckTimer($duration, $jstate);
                $this->WriteAttributeString('state', json_encode($jstate));
                $this->MonitorTemperature(true);

                if ($this->ReadPropertyBoolean('with_reduce_humidity') && $this->VarGet('ReduceHumidityPossible') == false) {
                    $notifications[] = $this->BuildNotification('ReduceHumidityImpossible');
                }
            } elseif ($duration > 0) {
                $suspended = $this->ReadPropertyBoolean('notification_control') ? (bool) $this->VarGet('SuspendNotification') : false;
                if ($suspended) {
                    $msg .= ', Benachrichtigung ausgesetzt';
                } else {
                    $msg .= ', Benachrichtigung senden';
                    $notifications[] = $this->BuildNotification('Duration');
                    $jstate['step'] = 'notified';
                }
                $sec = 0;
                $max_repetitions = $this->ReadPropertyInteger('max_repetitions');
                if ($max_repetitions != 0) {
                    $id = $this->ReadPropertyInteger('pause_varID');
                    $tval = $this->VMG_VariableIsValid($id) ? (int) GetValue($id) : $this->ReadPropertyInteger('pause_value');
                    if ($tval > 0) {
                        $repetition = ($jstate['repetition'] ?? 0) + 1;
                        if ($max_repetitions == -1 || $repetition <= $max_repetitions) {
                            $jstate['repetition'] = $repetition;
                            $sec = $this->CalcByTimeunit($this->ReadPropertyInteger('pause_timeunit'), $tval);
                            $msg .= ', Benachrichtigung wiederholen in ' . $sec . ' s';
                        }
                    }
                }
                $jstate['duration'] = 0;
                $this->SetCheckTimer($sec, $jstate);
                $this->WriteAttributeString('state', json_encode($jstate));
            } else {
                $msg .= ', keine Dauer festgelegt';
                $this->SetCheckTimer(0, $jstate);
                $this->WriteAttributeString('state', json_encode($jstate));
            }
        } else {
            if (($jstate['step'] ?? 'inactive') != 'inactive') {
                $msg .= ' => Lüftungsphase beenden';
                $this->MonitorTemperature(false);
                $this->AdjustTemperature(false, $jstate);
                $jstate['duration'] = 0;
                $this->SetCheckTimer(0, $jstate);
                $this->WriteAttributeString('state', json_encode($jstate));
            } else {
                $msg .= ' => Timer gelöscht';
                $this->VMG_MaintainTimer('CheckTimer', 0);
            }
        }

        IPS_SemaphoreLeave($this->SemaphoreID);

        $this->SendDebug(__FUNCTION__, $msg, 0);
        $this->VMG_AddModuleActivity($msg);

        foreach ($notifications as $n) {
            $this->RunNotification($n);
        }
    }

    private function BuildNotification(string $reason): array
    {
        $params = [
            'instanceID'   => $this->InstanceID,
            'reason'       => $reason,
            'ClosureState' => $this->VMG_GetValueFormattedByIdent('ClosureState'),
        ];
        if ($reason == 'Duration') {
            $triggerTime = (int) $this->VarGet('TriggerTime');
            $params['TriggerTime'] = $triggerTime;
            $params['duration'] = $triggerTime ? $this->VMG_seconds2duration(time() - $triggerTime) : '';
            $targets = [];
            foreach ($this->GetJsonProperty('lowering_targets') as $target) {
                $id = (int) ($target['varID'] ?? 0);
                if ($this->VMG_VariableIsValid($id)) {
                    $targets[] = $id;
                }
            }
            $params['targets'] = implode(',', $targets);
        }
        foreach ($this->GetAllValues() as $k => $v) {
            if ($v === null) {
                continue;
            }
            $params[$k] = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
        }
        if ($this->VarID('RiskOfMold')) {
            $params['RiskOfMoldText'] = $this->VMG_GetValueFormattedByIdent('RiskOfMold');
        }
        return $params;
    }

    private function RunNotification(array $params)
    {
        $script = $this->ReadPropertyString('notice_script');
        if ($script == '') {
            $this->SendDebug(__FUNCTION__, 'no notice script', 0);
            return;
        }
        $r = @IPS_RunScriptTextWaitEx($script, $params);
        $this->SendDebug(__FUNCTION__, 'reason=' . $params['reason'] . ' => ' . print_r($r, true), 0);
        $reason = $this->NotificationReasonText((string) $params['reason']);
        if ($r === false || $this->OutputHasError($r)) {
            $this->Log('error', 'Benachrichtigung „' . $reason . '“ fehlgeschlagen' . (is_string($r) && $r != '' ? ': ' . $this->ShortText($r) : ''));
        } else {
            $this->Log('speech', 'Benachrichtigung gesendet: ' . $reason);
        }
    }

    private function CalcByTimeunit(int $unit, int $val): int
    {
        $mul = [self::TIMEUNIT_SECONDS => 1, self::TIMEUNIT_MINUTES => 60, self::TIMEUNIT_HOURS => 3600, self::TIMEUNIT_DAYS => 86400];
        return $val * ($mul[$unit] ?? 0);
    }

    private function CalcDuration(): int
    {
        $state = $this->VarGet('ClosureState') == self::CLOSURE_TILT ? 'tilt' : 'open';
        $outsideID = $this->ReadPropertyInteger('outside_temp_varID');
        $hasOutside = $this->VMG_VariableIsValid($outsideID);
        $temp = $hasOutside ? (float) GetValue($outsideID) : 0.0;
        foreach ($this->GetJsonProperty('durations') as $duration) {
            $condition = $duration['condition'] ?? '';
            if (is_array($condition)) {
                $condition = json_encode($condition);
            }
            if (is_string($condition) && @json_decode($condition, true) != false) {
                if (IPS_IsConditionPassing($condition) == false) {
                    continue;
                }
            }
            if ($hasOutside && $temp > (float) $duration['max_temp']) {
                continue;
            }
            return $this->CalcByTimeunit((int) $duration['duration_timeunit'], (int) $duration[$state]);
        }
        return 0;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Sprachausgabe über Echo Remote (Alexa)
    // ------------------------------------------------------------------------------------------------------------

    /** Ruhezeit aktiv? (SelectTime-Werte als JSON) */
    private function IsQuietTime(): bool
    {
        if ($this->ReadPropertyBoolean('tts_quiet_enabled') == false) {
            return false;
        }
        $toMin = function (string $json): int {
            $t = @json_decode($json, true);
            return is_array($t) ? ((int) ($t['hour'] ?? 0)) * 60 + (int) ($t['minute'] ?? 0) : 0;
        };
        $from = $toMin($this->ReadPropertyString('tts_quiet_from'));
        $to = $toMin($this->ReadPropertyString('tts_quiet_to'));
        $now = (int) date('G') * 60 + (int) date('i');
        if ($from == $to) {
            return false;
        }
        return $from < $to ? ($now >= $from && $now < $to) : ($now >= $from || $now < $to);
    }

    private function GetRoomName(): string
    {
        $room = trim($this->ReadPropertyString('tts_room'));
        return $room != '' ? $room : IPS_GetName($this->InstanceID);
    }

    private function BuildSpeechText(string $template, array $v, int $triggerTime): string
    {
        return strtr($template, [
            '{room}'         => $this->GetRoomName(),
            '{humidity}'     => isset($v['IndoorHumidity']) ? (string) round($v['IndoorHumidity']) : '',
            '{wallhumidity}' => isset($v['WallSurfaceHumidity']) ? (string) round($v['WallSurfaceHumidity']) : '',
            '{temperature}'  => isset($v['IndoorTemperature']) ? (string) round($v['IndoorTemperature']) : '',
            '{minutes}'      => $triggerTime > 0 ? (string) round((time() - $triggerTime) / 60) : '',
        ]);
    }

    /** Text auf allen konfigurierten Echo-Geräten ausgeben */
    private function Speak(string $text, bool $ignoreQuietTime = false): bool
    {
        if ($text == '') {
            return false;
        }
        if ($ignoreQuietTime == false && $this->IsQuietTime()) {
            $this->SendDebug(__FUNCTION__, 'quiet time => skip: ' . $text, 0);
            $this->Log('speech', 'Ansage wegen Ruhezeit übersprungen: „' . $text . '“');
            return false;
        }
        if (function_exists('ECHOREMOTE_TextToSpeech') == false) {
            $this->SendDebug(__FUNCTION__, 'module "Echo Remote" not installed', 0);
            $this->VMG_AddModuleActivity('Ansage nicht möglich: Modul "Echo Remote" ist nicht installiert');
            $this->Log('error', 'Ansage nicht möglich: Modul „Echo Remote“ ist nicht installiert');
            return false;
        }
        $ok = false;
        $okNames = [];
        $failNames = [];
        foreach ($this->GetJsonProperty('tts_devices') as $dev) {
            $id = (int) ($dev['instanceID'] ?? 0);
            if ($this->VMG_IsValidID($id) == false || IPS_InstanceExists($id) == false) {
                continue;
            }
            $volume = (int) ($dev['volume'] ?? 0);
            try {
                if ($volume > 0 && function_exists('ECHOREMOTE_TextToSpeechVolume')) {
                    $r = @ECHOREMOTE_TextToSpeechVolume($id, $text, $volume);
                } else {
                    $r = @ECHOREMOTE_TextToSpeech($id, $text);
                }
            } catch (Throwable $e) {
                $r = false;
                $this->SendDebug(__FUNCTION__, 'echo ' . $id . ': ' . $e->getMessage(), 0);
            }
            $this->SendDebug(__FUNCTION__, 'echo ' . $id . ' volume=' . $volume . ' => ' . $this->VMG_bool2str($r) . ': ' . $text, 0);
            $ok = $ok || (bool) $r;
            if ($r) {
                $okNames[] = IPS_GetName($id);
            } else {
                $failNames[] = IPS_GetName($id);
            }
        }
        $this->VMG_AddModuleActivity('Ansage: ' . $text . ($ok ? '' : ' (fehlgeschlagen)'));
        if ($okNames != []) {
            $this->Log('speech', 'Ansage an ' . implode(', ', $okNames) . ': „' . $text . '“');
        }
        if ($failNames != []) {
            $this->Log('error', 'Ansage fehlgeschlagen, Echo nicht erreichbar: ' . implode(', ', $failNames));
        } elseif ($okNames == []) {
            $this->Log('error', 'Ansage fehlgeschlagen: kein gültiges Echo-Gerät ausgewählt');
        }
        return $ok;
    }

    /** Ansagen und Benachrichtigung "Lüften fertig" bzw. "Lüften dringend" (nur bei Zustandswechsel) */
    private function HandleAnnouncements(int $advice, array $v, int $closure, int $triggerTime, bool $suspended)
    {
        $a = $this->GetJsonAttribute('announce');
        $last = (int) ($a['advice'] ?? -1);
        $now = time();
        $hasEcho = $this->GetJsonProperty('tts_devices') != [];

        if ($advice == self::ADVICE_CLOSE && $closure != self::CLOSURE_CLOSE) {
            $first = $last != self::ADVICE_CLOSE;
            $repeatMin = $this->ReadPropertyInteger('tts_repeat');
            $maxCount = 1 + max(0, $this->ReadPropertyInteger('tts_repeat_max'));
            $count = (int) ($a['count'] ?? 0);
            $due = $first || ($repeatMin > 0 && $count < $maxCount && $now - (int) ($a['ts'] ?? 0) >= $repeatMin * 60);
            if ($due && $suspended == false) {
                if ($first) {
                    $this->RunNotification($this->BuildNotification('VentilationDone'));
                }
                if ($hasEcho && $this->ReadPropertyBoolean('tts_on_done')) {
                    $this->Speak($this->BuildSpeechText($this->ReadPropertyString('tts_text_done'), $v, $triggerTime));
                }
                $a['count'] = $first ? 1 : $count + 1;
                $a['ts'] = $now;
            }
        } else {
            $a['count'] = 0;
        }

        if ($advice == self::ADVICE_URGENT && $last != self::ADVICE_URGENT && $suspended == false
            && $hasEcho && $this->ReadPropertyBoolean('tts_on_urgent')) {
            $this->Speak($this->BuildSpeechText($this->ReadPropertyString('tts_text_urgent'), $v, $triggerTime));
        }

        $a['advice'] = $advice;
        $this->WriteAttributeString('announce', json_encode($a));
    }

    // ------------------------------------------------------------------------------------------------------------
    // Raumklima, Schimmelschutz, Energie
    // ------------------------------------------------------------------------------------------------------------

    /** innerer Wärmeübergangswiderstand Rsi gemäß gewählter Wandsituation */
    private function GetWallRsi(): float
    {
        $map = [
            self::WALL_SITUATION_FREE      => 0.13,
            self::WALL_SITUATION_DIN       => 0.25,
            self::WALL_SITUATION_FURNITURE => 0.50,
            self::WALL_SITUATION_BUILTIN   => 1.00,
        ];
        $situation = $this->ReadPropertyInteger('wall_situation');
        return $map[$situation] ?? max(0.04, $this->ReadPropertyFloat('wall_rsi'));
    }

    /** Wärmedurchlasswiderstand der Wandschichten (ohne Übergangswiderstände) aus U-Wert bzw. RT */
    private function GetWallLayerResistance(): ?float
    {
        switch ($this->ReadPropertyInteger('wall_mode')) {
            case self::WALL_MODE_U:
                return VMGBuildingPhysics::LayerResistanceFromU($this->ReadPropertyFloat('wall_u_value'));
            case self::WALL_MODE_RT:
                return VMGBuildingPhysics::LayerResistanceFromRT($this->ReadPropertyFloat('thermal_resistance'));
            case self::WALL_MODE_MEASURED:
                $cal = $this->GetJsonAttribute('calibration');
                return isset($cal['R']) && $cal['R'] > 0 ? (float) $cal['R'] : null;
        }
        return null;
    }

    /**
     * Temperaturfaktor der Wand für die gewählte Wandsituation (ohne Sensor-Modus).
     * Bei $rsi = null wird das Rsi der Wandsituation verwendet.
     */
    private function CalcWallFRsi(?float $rsi = null): ?float
    {
        if ($this->ReadPropertyInteger('wall_mode') == self::WALL_MODE_FRSI) {
            return $this->ReadPropertyFloat('wall_frsi');
        }
        $r = $this->GetWallLayerResistance();
        if ($r === null) {
            return null;
        }
        return VMGBuildingPhysics::TemperatureFactorFromLayers($r, $rsi ?? $this->GetWallRsi());
    }

    /** Plausibilitätsgrenzen der Messwerte */
    private function SensorRanges(): array
    {
        return [
            'indoor_temp_varID'  => [-5, 45, 'Raumtemperatur (innen)'],
            'indoor_hum_varID'   => [1, 100, 'Relative Luftfeuchte (innen)'],
            'outside_temp_varID' => [-45, 50, 'Außentemperatur'],
            'outside_hum_varID'  => [1, 100, 'Relative Luftfeuchte (außen)'],
            'air_pressure_varID' => [700, 1100, 'Luftdruck'],
            'wall_temp_varID'    => [-30, 45, 'Wandoberflächentemperatur (Sensor)'],
        ];
    }

    /** liest einen Messwert; unplausible Werte werden verworfen (null) */
    /** Raumvolumen in m³ aus Fläche und Höhe */
    private function GetRoomVolume(): float
    {
        return max(0.0, $this->ReadPropertyFloat('room_area')) * max(0.0, $this->ReadPropertyFloat('room_height'));
    }

    private function ReadFloatVar(string $prop): ?float
    {
        $id = $this->ReadPropertyInteger($prop);
        if ($this->VMG_VariableIsValid($id) == false) {
            return null;
        }
        $val = (float) GetValue($id);
        $range = $this->SensorRanges()[$prop] ?? null;
        if ($range !== null && ($val < $range[0] || $val > $range[1])) {
            return null;
        }
        return $val;
    }

    /** Sensorüberwachung: Ausfall (keine Aktualisierung) und unplausible Werte */
    private function CheckSensors(): array
    {
        $status = self::SENSOR_OK;
        $problems = [];
        $timeout = $this->ReadPropertyInteger('sensor_timeout') * 60;
        foreach ($this->SensorRanges() as $prop => [$min, $max, $caption]) {
            $id = $this->ReadPropertyInteger($prop);
            if ($this->VMG_VariableIsValid($id) == false) {
                continue;
            }
            if ($prop == 'wall_temp_varID' && $this->ReadPropertyInteger('wall_mode') != self::WALL_MODE_SENSOR) {
                continue;
            }
            $val = (float) GetValue($id);
            if ($val < $min || $val > $max) {
                $status = self::SENSOR_IMPLAUSIBLE;
                $problems[] = $this->Translate($caption) . ': ' . $this->VMG_TranslateFormat('unplausibler Wert {value}', ['{value}' => (string) round($val, 2)]);
                continue;
            }
            if ($timeout > 0) {
                $updated = (int) (IPS_GetVariable($id)['VariableUpdated'] ?? 0);
                if ($updated > 0 && time() - $updated > $timeout) {
                    $status = max($status, self::SENSOR_STALE);
                    $problems[] = $this->Translate($caption) . ': ' . $this->VMG_TranslateFormat('keine Aktualisierung seit {time}', ['{time}' => date('d.m.Y H:i', $updated)]);
                }
            }
        }
        return [$status, $problems];
    }

    /**
     * Berechnet alle Werte aus den aktuellen Messwerten (ohne Zeitintegration).
     * Nicht berechenbare Werte fehlen bzw. sind null.
     */
    private function GetAllValues(): array
    {
        $v = [];

        $te = $this->ReadFloatVar('outside_temp_varID');
        $phie = $this->ReadFloatVar('outside_hum_varID');
        $ti = $this->ReadFloatVar('indoor_temp_varID');
        $phii = $this->ReadFloatVar('indoor_hum_varID');

        // Luftdruck: absoluter Druck am Standort; ein auf Meereshöhe reduzierter Wert (QNH) wird umgerechnet
        $pressure = $this->ReadFloatVar('air_pressure_varID');
        if ($pressure !== null && $this->ReadPropertyBoolean('air_pressure_sealevel')) {
            $pressure = $pressure * VMGBuildingPhysics::PressureFromAltitude((float) $this->ReadPropertyInteger('altitude')) / VMGBuildingPhysics::STANDARD_PRESSURE;
        }
        if ($pressure === null || $pressure < 500) {
            $pressure = VMGBuildingPhysics::PressureFromAltitude((float) $this->ReadPropertyInteger('altitude'));
        }
        $v['AirPressure'] = $pressure;


        [$sensorStatus, $problems] = $this->CheckSensors();
        $v['SensorStatus'] = $sensorStatus;
        if ($problems != []) {
            $v['SensorProblems'] = implode('; ', $problems);
        }
        $climate = $this->GetJsonAttribute('climate');
        $v['HumidityPeak'] = isset($climate['peak']);
        if (isset($climate['critDays'])) {
            $v['CriticalDays7d'] = (int) $climate['critDays'];
        }

        if ($te !== null) {
            $v['OutsideTemperature'] = $te;
            if ($phie !== null && $phie > 0) {
                $v['OutsideHumidity'] = $phie;
                $v['OutsideDewpoint'] = VMGBuildingPhysics::DewPoint($te, $phie);
                $v['OutsideAbsoluteHumidity'] = VMGBuildingPhysics::AbsoluteHumidity($te, $phie);
                $v['OutsideSpecificHumidity'] = VMGBuildingPhysics::SpecificHumidity($te, $phie, $pressure);
            }
        }

        $indoorValid = $ti !== null && $phii !== null && $phii > 0;
        if ($ti !== null) {
            $v['IndoorTemperature'] = $ti;
        }
        if ($indoorValid) {
            $v['IndoorHumidity'] = $phii;
            $v['IndoorDewpoint'] = VMGBuildingPhysics::DewPoint($ti, $phii);
            $v['IndoorAbsoluteHumidity'] = VMGBuildingPhysics::AbsoluteHumidity($ti, $phii);
            $v['IndoorSpecificHumidity'] = VMGBuildingPhysics::SpecificHumidity($ti, $phii, $pressure);
        }

        if (isset($v['IndoorAbsoluteHumidity'], $v['OutsideAbsoluteHumidity'])) {
            $v['HumidityDifference'] = $v['IndoorAbsoluteHumidity'] - $v['OutsideAbsoluteHumidity'];
        }
        if (isset($v['IndoorSpecificHumidity'], $v['OutsideSpecificHumidity'])) {
            $hyst = $this->ReadPropertyFloat('reduce_humidity_hysteresis');
            $v['ReduceHumidityPossible'] = $v['OutsideSpecificHumidity'] <= ($v['IndoorSpecificHumidity'] - $hyst);
        }

        // Schimmelschutz
        if ($indoorValid) {
            $v['TF60'] = VMGBuildingPhysics::SurfaceTemperatureForHumidity($ti, $phii, 60);
            $v['TF70'] = VMGBuildingPhysics::SurfaceTemperatureForHumidity($ti, $phii, 70);
            $v['TF80'] = VMGBuildingPhysics::SurfaceTemperatureForHumidity($ti, $phii, 80);

            // Wandträgheit: optional geglättete Außentemperatur für das stationäre Wandmodell
            $teWall = $te;
            if ($te !== null && $this->ReadPropertyFloat('outside_temp_smoothing') > 0) {
                $c = $this->GetJsonAttribute('climate');
                if (isset($c['teSmooth'])) {
                    $teWall = (float) $c['teSmooth'];
                }
                $v['OutsideTemperatureSmoothed'] = $teWall;
            }

            $tsi = null;
            $fRsi = null;
            if ($this->ReadPropertyInteger('wall_mode') == self::WALL_MODE_SENSOR) {
                $tsi = $this->ReadFloatVar('wall_temp_varID');
                if ($tsi !== null && $te !== null) {
                    $fRsi = VMGBuildingPhysics::TemperatureFactor($ti, $te, $tsi);
                }
            } else {
                $fRsi = $this->CalcWallFRsi();
                if ($fRsi !== null && $teWall !== null) {
                    // nur bei Heizbetrieb (innen wärmer als außen) ist das stationäre Modell sinnvoll;
                    // im Sommer liegt die Wand näherungsweise auf Raumtemperatur
                    $tsi = $ti > $teWall ? VMGBuildingPhysics::SurfaceTemperature($ti, $teWall, $fRsi) : $ti;
                }
            }
            if (in_array($this->ReadPropertyInteger('wall_mode'), [self::WALL_MODE_U, self::WALL_MODE_RT, self::WALL_MODE_MEASURED])) {
                $v['WallRsi'] = $this->GetWallRsi();
            }
            if ($fRsi !== null) {
                $v['TemperatureFactor'] = $fRsi;
                // Mindestwärmeschutz wird immer mit dem Bemessungswert Rsi = 0,25 bewertet (unabhängig von Möbeln)
                $fDin = $fRsi;
                if (in_array($this->ReadPropertyInteger('wall_mode'), [self::WALL_MODE_U, self::WALL_MODE_RT, self::WALL_MODE_MEASURED])) {
                    $fDin = $this->CalcWallFRsi(self::RSI_DIN);
                }
                $v['MinimumInsulation'] = $fDin !== null && round($fDin, 2) >= self::FRSI_MIN;
            }
            if ($tsi !== null) {
                $phisi = VMGBuildingPhysics::SurfaceHumidity($ti, $phii, $tsi);
                $v['WallTemperature'] = $tsi;
                $v['WallSurfaceHumidity'] = $phisi;
                $v['MoldSafetyMargin'] = $tsi - $v['TF80'];
                $v['MaxIndoorHumidity'] = min(100.0, VMGBuildingPhysics::MaxIndoorHumidity($ti, $tsi, $this->ReadPropertyFloat('mold_alarm_humidity')));
                $v['RiskOfMold'] = $this->ClassifyMoldRisk($phisi, $tsi, $v['IndoorDewpoint']);
            }
        }

        // Lüftungsempfehlung
        if ($te !== null) {
            $v['RecommendedVentilationDuration'] = VMGBuildingPhysics::RecommendedVentilationDuration($te);
        }

        // Lüftungswärmeverlust
        if ($ti !== null && $te !== null && $this->VarID('ClosureState')) {
            $closure = (int) $this->VarGet('ClosureState');
            $ach = 0.0;
            if ($closure == self::CLOSURE_OPEN) {
                $ach = $this->ReadPropertyFloat('ach_open');
            } elseif ($closure == self::CLOSURE_TILT) {
                $ach = $this->ReadPropertyFloat('ach_tilt');
            }
            $v['RoomVolume'] = $this->GetRoomVolume();
            $v['HeatLossPower'] = VMGBuildingPhysics::VentilationHeatLoss($this->GetRoomVolume(), $ach, $ti, $te);
        }

        return $v;
    }

    /** Risikostufe aus der relativen Feuchte an der Oberfläche */
    private function ClassifyMoldRisk(float $phisi, float $tsi, ?float $dewpoint): int
    {
        $warn = $this->ReadPropertyFloat('mold_warn_humidity');
        $alarm = $this->ReadPropertyFloat('mold_alarm_humidity');
        $thresholds = [
            self::RISK_LOW       => 60.0,
            self::RISK_ELEVATED  => $warn,
            self::RISK_HIGH      => $alarm,
            self::RISK_CONDENSATION => 100.0,
        ];
        $level = self::RISK_NONE;
        foreach ($thresholds as $lvl => $limit) {
            if ($phisi >= $limit) {
                $level = $lvl;
            }
        }
        if ($dewpoint !== null && $tsi <= $dewpoint) {
            $level = self::RISK_CONDENSATION;
        }

        // Hysterese: Stufe nur absenken, wenn die Schwelle der bisherigen Stufe deutlich unterschritten ist
        $climate = $this->GetJsonAttribute('climate');
        $prev = (int) ($climate['risk'] ?? self::RISK_NONE);
        if ($level < $prev && isset($thresholds[$prev]) && $phisi > $thresholds[$prev] - self::RISK_HYSTERESIS) {
            $level = $prev;
        }
        return $level;
    }

    /** Richtwert max. Raumluftfeuchte je Raumtyp */
    private function GetIndoorHumidityMax(): float
    {
        $map = [
            self::ROOM_LIVING  => 60.0, // Wohnraum, Küche
            self::ROOM_BEDROOM => 55.0, // Schlafzimmer: kühler, Feuchteeintrag nachts
            self::ROOM_BATH    => 70.0, // Bad: kurze Spitzen tolerierbar, Abbau über Duscherkennung
            self::ROOM_CELLAR  => 65.0, // Keller: unbeheizt, Sommerkondensation beachten
        ];
        return $map[$this->ReadPropertyInteger('room_type')] ?? $this->ReadPropertyFloat('indoor_hum_max');
    }

    private function CalcVentilationAdvice(array $v, int $closure, int $triggerTime): ?int
    {
        if (isset($v['IndoorHumidity']) == false) {
            return null;
        }
        $rhMax = $this->GetIndoorHumidityMax();
        $peak = (bool) ($v['HumidityPeak'] ?? false);
        $phii = $v['IndoorHumidity'];
        $phisi = $v['WallSurfaceHumidity'] ?? null;
        $dryingPossible = $v['ReduceHumidityPossible'] ?? (isset($v['HumidityDifference']) ? $v['HumidityDifference'] > 0.5 : true);

        // Bedarf aus Feuchte
        $humNeed = self::ADVICE_NONE;
        if ($phii >= $rhMax + 10 || ($phisi !== null && $phisi >= $this->ReadPropertyFloat('mold_alarm_humidity'))) {
            $humNeed = self::ADVICE_URGENT;
        } elseif ($phii > $rhMax || ($phisi !== null && $phisi >= $this->ReadPropertyFloat('mold_warn_humidity'))) {
            $humNeed = self::ADVICE_RECOMMENDED;
        }
        if ($peak) {
            // nach dem Duschen/Kochen sofort lüften, auch wenn außen absolut etwas feuchter ist
            $humNeed = self::ADVICE_URGENT;
            $dryingPossible = $dryingPossible || ($v['HumidityDifference'] ?? 1) > 0;
        }

        if ($closure != self::CLOSURE_CLOSE) {
            // Fenster offen/gekippt
            if ($humNeed != self::ADVICE_NONE && $dryingPossible == false) {
                return self::ADVICE_CLOSE;
            }
            $heatingSeason = isset($v['OutsideTemperature']) && $v['OutsideTemperature'] < $this->ReadPropertyFloat('heating_limit');
            // Feuchte-Kriterium: 70 % des Feuchteüberschusses (innen - außen, absolut) seit dem Öffnen abgeführt
            if ($peak == false && $heatingSeason && $triggerTime > 0 && time() - $triggerTime >= 180
                && isset($v['AbsStart'], $v['IndoorAbsoluteHumidity'], $v['OutsideAbsoluteHumidity'])) {
                $surplus = $v['AbsStart'] - $v['OutsideAbsoluteHumidity'];
                if ($surplus > 1.0 && $v['AbsStart'] - $v['IndoorAbsoluteHumidity'] >= 0.7 * $surplus) {
                    return self::ADVICE_CLOSE;
                }
            }
            // Obergrenze: spätestens nach der doppelten Stoßlüftungsdauer schließen (Auskühlen der Wände, Energie)
            if ($heatingSeason && $triggerTime > 0 && isset($v['RecommendedVentilationDuration'])
                && time() - $triggerTime >= 2 * $v['RecommendedVentilationDuration'] * 60) {
                return self::ADVICE_CLOSE;
            }
            if ($peak == false && $triggerTime > 0 && isset($v['RecommendedVentilationDuration']) && $humNeed != self::ADVICE_URGENT) {
                $limit = $v['RecommendedVentilationDuration'] * 60;
                $heating = isset($v['OutsideTemperature']) && $v['OutsideTemperature'] < $this->ReadPropertyFloat('heating_limit');
                if ($heating && time() - $triggerTime >= $limit) {
                    return self::ADVICE_CLOSE;
                }
            }
            return self::ADVICE_RUNNING;
        }

        if ($humNeed != self::ADVICE_NONE) {
            return $dryingPossible ? $humNeed : self::ADVICE_NOT_USEFUL;
        }
        return self::ADVICE_NONE;
    }

    /**
     * Aktualisiert alle Klimavariablen; integriert zeitabhängige Größen (kritische Stunden, Energie)
     * und löst ggf. Schimmel-Benachrichtigungen aus.
     */
    private function UpdateClimate()
    {
        if ($this->IsOperational() == false) {
            return;
        }
        if (IPS_SemaphoreEnter($this->SemaphoreID . '_climate', self::SEMAPHORE_TIMEOUT) == false) {
            return;
        }

        $now = time();
        $c = $this->GetJsonAttribute('climate');

        // geglättete Außentemperatur (exponentieller Mittelwert, Zeitkonstante in Stunden)
        $tau = $this->ReadPropertyFloat('outside_temp_smoothing');
        $te = $this->ReadFloatVar('outside_temp_varID');
        if ($tau > 0 && $te !== null) {
            $prev = isset($c['teSmooth']) ? (float) $c['teSmooth'] : $te;
            $dtS = isset($c['ts']) ? max(0, $now - (int) $c['ts']) : 0;
            $alpha = 1 - exp(-$dtS / ($tau * 3600));
            $c['teSmooth'] = $prev + $alpha * ($te - $prev);
        } else {
            unset($c['teSmooth']);
        }
        $this->WriteAttributeString('climate', json_encode($c));

        $v = $this->GetAllValues();
        $closure = (int) $this->VarGet('ClosureState');
        $triggerTime = $this->VarID('TriggerTime') ? (int) $this->VarGet('TriggerTime') : 0;

        // Zeitintegration seit letzter Berechnung (Lücken, z. B. nach Neustart, werden begrenzt)
        $interval = max(1, $this->ReadPropertyInteger('update_interval')) * 60;
        $lastTs = (int) ($c['ts'] ?? 0);
        $dt = $lastTs > 0 ? max(0, min($now - $lastTs, 2 * $interval)) : 0;

        $buckets = $c['buckets'] ?? [];
        if ($dt > 0 && ($c['critical'] ?? false)) {
            $key = (string) intdiv($now, 3600);
            $buckets[$key] = ($buckets[$key] ?? 0) + $dt;
        }
        $nowHour = intdiv($now, 3600);
        $crit24 = 0;
        $crit7d = 0;
        foreach ($buckets as $hour => $sec) {
            if ((int) $hour <= $nowHour - 168) {
                unset($buckets[$hour]);
                continue;
            }
            $crit7d += $sec;
            if ((int) $hour > $nowHour - 24) {
                $crit24 += $sec;
            }
        }

        // Tage (Kalendertage, letzte 7) mit mindestens critical_hours_limit kritischen Stunden
        $limitH = $this->ReadPropertyFloat('critical_hours_limit');
        $perDay = [];
        foreach ($buckets as $hour => $sec) {
            $d = date('Ymd', (int) $hour * 3600);
            $perDay[$d] = ($perDay[$d] ?? 0) + $sec;
        }
        $critDays = 0;
        if ($limitH > 0) {
            foreach ($perDay as $sec) {
                if ($sec / 3600 >= $limitH) {
                    $critDays++;
                }
            }
        }
        $daysLimit = $this->ReadPropertyInteger('critical_days_limit');
        $longTerm = $daysLimit > 0 && $critDays >= $daysLimit;
        $c['critDays'] = $critDays;

        // Feuchtespitze (Duschen, Kochen, Wäsche): schneller Anstieg der Raumfeuchte
        $peakActive = false;
        $phiNow = $v['IndoorHumidity'] ?? null;
        if ($this->ReadPropertyBoolean('with_peak_detection') && $phiNow !== null) {
            $window = max(1, $this->ReadPropertyInteger('peak_window')) * 60;
            $hist = [];
            foreach ($c['rhHist'] ?? [] as $h) {
                if ($now - (int) $h[0] <= $window) {
                    $hist[] = $h;
                }
            }
            $hist[] = [$now, $phiNow];
            $c['rhHist'] = $hist;
            $minRh = min(array_column($hist, 1));
            if (isset($c['peak'])) {
                $base = (float) $c['peak']['base'];
                // Ende: Feuchte wieder nahe Ausgangswert bzw. unter Richtwert, spätestens nach 3 h
                if ($phiNow <= $base + 3 || $phiNow <= $this->GetIndoorHumidityMax() || $now - (int) $c['peak']['since'] > 3 * 3600) {
                    unset($c['peak']);
                    $this->VMG_AddModuleActivity(sprintf('Feuchtespitze beendet (%.2f %%)', $phiNow));
                }
            } elseif ($phiNow - $minRh >= $this->ReadPropertyFloat('peak_rise')) {
                $c['peak'] = ['since' => $now, 'base' => $minRh];
                $this->VMG_AddModuleActivity(sprintf('Feuchtespitze erkannt (%.2f %% -> %.2f %%)', $minRh, $phiNow));
                $this->Log('warn', 'Feuchtespitze erkannt: Raumfeuchte ' . $this->Num($minRh, 0) . ' → ' . $this->Num($phiNow, 0) . ' % in ' . $this->ReadPropertyInteger('peak_window') . ' min');
                $peakNew = true;
            }
            $peakActive = isset($c['peak']);
        } else {
            unset($c['peak'], $c['rhHist']);
        }
        $v['HumidityPeak'] = $peakActive;
        $v['CriticalDays7d'] = $critDays;

        $today = date('Ymd', $now);
        $energyToday = (float) ($c['energyToday'] ?? 0);
        $energyEvent = (float) ($c['energyEvent'] ?? 0);
        if (($c['energyDay'] ?? $today) != $today) {
            $energyToday = 0.0;
        }
        if ($dt > 0 && ($c['power'] ?? 0) > 0) {
            $kwh = (float) $c['power'] * $dt / 3600 / 1000;
            $energyToday += $kwh;
            $energyEvent += $kwh;
        }
        if ($closure != self::CLOSURE_CLOSE && (int) ($c['closure'] ?? self::CLOSURE_CLOSE) == self::CLOSURE_CLOSE) {
            $energyEvent = 0.0; // neue Lüftung beginnt
            // absolute Raumfeuchte beim Öffnen merken (Kriterium "Lüften fertig", berücksichtigt Raumgröße/Fenster automatisch)
            if (isset($v['IndoorAbsoluteHumidity'])) {
                $c['absStart'] = $v['IndoorAbsoluteHumidity'];
            } else {
                unset($c['absStart']);
            }
        }
        if ($closure == self::CLOSURE_CLOSE) {
            unset($c['absStart']);
        }
        if (isset($c['absStart'])) {
            $v['AbsStart'] = (float) $c['absStart'];
        }

        $alarm = $this->ReadPropertyFloat('mold_alarm_humidity');
        $risk = $v['RiskOfMold'] ?? null;
        $critical = isset($v['WallSurfaceHumidity']) && $v['WallSurfaceHumidity'] >= $alarm;

        // Benachrichtigung Schimmelrisiko (nur bei steigender Flanke)
        $notifications = [];
        $notifyLevel = $this->ReadPropertyInteger('mold_notify_level');
        $suspended = $this->ReadPropertyBoolean('notification_control') ? (bool) $this->VarGet('SuspendNotification') : false;
        if ($risk !== null && $notifyLevel > 0) {
            $wasNotified = (bool) ($c['riskNotified'] ?? false);
            if ($risk >= $notifyLevel && $wasNotified == false) {
                if ($suspended == false) {
                    $notifications[] = 'MoldRisk';
                }
                $c['riskNotified'] = true;
            } elseif ($risk < $notifyLevel) {
                $c['riskNotified'] = false;
            }
            $wasDur = (bool) ($c['durationNotified'] ?? false);
            if ($limitH > 0 && $crit24 / 3600 >= $limitH && $wasDur == false) {
                if ($suspended == false) {
                    $notifications[] = 'MoldCriticalDuration';
                }
                $c['durationNotified'] = true;
            } elseif ($crit24 / 3600 < $limitH * 0.5) {
                $c['durationNotified'] = false;
            }
        }
        if ($risk !== null && $notifyLevel > 0) {
            $wasLong = (bool) ($c['longTermNotified'] ?? false);
            if ($longTerm && $wasLong == false) {
                if ($suspended == false) {
                    $notifications[] = 'MoldLongTerm';
                }
                $c['longTermNotified'] = true;
            } elseif ($longTerm == false) {
                $c['longTermNotified'] = false;
            }
        }
        if (isset($peakNew) && $suspended == false) {
            $notifications[] = 'HumidityPeak';
        }
        $sensorStatus = (int) $v['SensorStatus'];
        $prevSensorStatus = (int) ($c['sensorStatus'] ?? self::SENSOR_OK);
        if ($sensorStatus != $prevSensorStatus) {
            $this->Log('error', $sensorStatus == self::SENSOR_OK ? 'Sensoren wieder in Ordnung' : 'Sensorproblem: ' . ($v['SensorProblems'] ?? ''));
        }
        if ($sensorStatus != self::SENSOR_OK && $prevSensorStatus == self::SENSOR_OK) {
            $this->VMG_AddModuleActivity('Sensorproblem: ' . ($v['SensorProblems'] ?? ''));
            if ($suspended == false) {
                $notifications[] = 'SensorFault';
            }
        }
        $c['sensorStatus'] = $sensorStatus;
        if ($risk !== null && $risk != (int) ($c['risk'] ?? -1)) {
            $this->VMG_AddModuleActivity('Schimmelrisiko geändert auf ' . $risk . sprintf(' (Oberflächenfeuchte %.2f %%)', $v['WallSurfaceHumidity'] ?? 0));
            if (isset($c['risk'])) {
                $names = $this->RiskNames();
                $this->Log('mold', 'Schimmelrisiko ' . ($names[(int) $c['risk']] ?? '?') . ' → ' . ($names[$risk] ?? '?')
                    . ' (Wand ' . $this->Num($v['WallTemperature'] ?? null, 1) . ' °C, TF80 ' . $this->Num($v['TF80'] ?? null, 1)
                    . ' °C, Feuchte an der Wand ' . $this->Num($v['WallSurfaceHumidity'] ?? null, 0) . ' %)');
            }
        }

        $c = array_merge($c, [
            'ts'          => $now,
            'critical'    => $critical,
            'buckets'     => $buckets,
            'power'       => $v['HeatLossPower'] ?? 0,
            'energyDay'   => $today,
            'energyToday' => $energyToday,
            'energyEvent' => $energyEvent,
            'closure'     => $closure,
            'risk'        => $risk ?? ($c['risk'] ?? self::RISK_NONE),
        ]);
        $this->WriteAttributeString('climate', json_encode($c));

        IPS_SemaphoreLeave($this->SemaphoreID . '_climate');

        // Variablen schreiben (Float immer auf 2 Nachkommastellen)
        $floatIdents = [
            'IndoorDewpoint', 'IndoorAbsoluteHumidity', 'IndoorSpecificHumidity',
            'OutsideDewpoint', 'OutsideAbsoluteHumidity', 'OutsideSpecificHumidity', 'HumidityDifference',
            'WallTemperature', 'WallSurfaceHumidity', 'TF60', 'TF70', 'TF80', 'MoldSafetyMargin',
            'MaxIndoorHumidity', 'TemperatureFactor', 'RecommendedVentilationDuration', 'HeatLossPower',
        ];
        foreach ($floatIdents as $ident) {
            if (isset($v[$ident])) {
                $this->VMG_SetValueIfChanged($ident, round((float) $v[$ident], 2));
            }
        }
        if (isset($v['RiskOfMold'])) {
            $this->VMG_SetValueIfChanged('RiskOfMold', (int) $v['RiskOfMold']);
            $this->VMG_SetValueIfChanged('CriticalHours24h', round($crit24 / 3600, 2));
            $this->VMG_SetValueIfChanged('CriticalHours7d', round($crit7d / 3600, 2));
        }
        $this->VMG_SetValueIfChanged('SensorStatus', $sensorStatus);
        if ($this->ReadPropertyBoolean('with_peak_detection')) {
            $this->VMG_SetValueIfChanged('HumidityPeak', $peakActive);
        }
        if (isset($v['RiskOfMold'])) {
            $this->VMG_SetValueIfChanged('CriticalDays7d', $critDays);
            if ((bool) $this->VarGet('LongTermMoldWarning') != $longTerm) {
                $this->Log('mold', $longTerm
                    ? 'Langzeitwarnung Schimmel: an ' . $critDays . ' von 7 Tagen jeweils mindestens ' . $this->Num($limitH, 0) . ' h kritische Feuchte an der Wand'
                    : 'Langzeitwarnung Schimmel aufgehoben');
            }
            $this->VMG_SetValueIfChanged('LongTermMoldWarning', $longTerm);
        }
        $this->LogHumidityLimit($v);
        if (isset($v['MinimumInsulation'])) {
            $this->VMG_SetValueIfChanged('MinimumInsulation', (bool) $v['MinimumInsulation']);
        }
        if (isset($v['ReduceHumidityPossible'])) {
            $this->VMG_SetValueIfChanged('ReduceHumidityPossible', (bool) $v['ReduceHumidityPossible']);
        }
        if ($this->ReadPropertyBoolean('with_energy')) {
            $this->VMG_SetValueIfChanged('HeatLossEnergyToday', round($energyToday, 2));
            $this->VMG_SetValueIfChanged('HeatLossEnergyVentilation', round($energyEvent, 2));
        }
        if ($this->ReadPropertyBoolean('with_advice')) {
            $advice = $this->CalcVentilationAdvice($v, $closure, $triggerTime);
            if ($advice !== null) {
                $this->LogAdviceChange($advice, $v);
                $this->VMG_SetValueIfChanged('VentilationAdvice', $advice);
                $this->HandleAnnouncements($advice, $v, $closure, $triggerTime, $suspended);
            }
        }

        $notifications = array_merge($notifications, $this->UpdateVentilationReminders($v, $closure, $suspended));

        foreach ($notifications as $reason) {
            $this->VMG_AddModuleActivity('Benachrichtigung ' . $reason);
            $this->RunNotification($this->BuildNotification($reason));
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Lüftungen zählen, "Lange nicht gelüftet", "Fenster zu lange offen"
    // ------------------------------------------------------------------------------------------------------------

    /** Millisekunden bis kurz nach Mitternacht (Tagesreset) */
    private function MsecUntilMidnight(): int
    {
        $now = time();
        $next = mktime(0, 0, 5, (int) date('n', $now), (int) date('j', $now) + 1, (int) date('Y', $now));
        return max(60, $next - $now) * 1000;
    }

    /** Zustand der Lüftungszählung laden; bei neuem Tag werden die Tageswerte zurückgesetzt */
    private function GetVentilationState(): array
    {
        $vs = $this->GetJsonAttribute('ventilation');
        $today = date('Ymd');
        if (($vs['day'] ?? '') != $today) {
            if (isset($vs['day'])) {
                $this->VMG_AddModuleActivity(sprintf('Tageswerte zurückgesetzt (gestern %d Lüftungen, %.2f min)', (int) ($vs['count'] ?? 0), ((int) ($vs['seconds'] ?? 0)) / 60));
                $this->LogDailySummary($vs);
            }
            $vs['day'] = $today;
            $vs['count'] = 0;
            $vs['seconds'] = 0;
            $vs['enough'] = false;
            $vs['elevated'] = false;
        }
        if (isset($vs['lastEnd']) == false) {
            // Bezugszeitpunkt für "Lange nicht gelüftet", solange noch keine Lüftung gezählt wurde
            $vs['lastEnd'] = time();
        }
        return $vs;
    }

    private function SaveVentilationState(array $vs)
    {
        $this->WriteAttributeString('ventilation', json_encode($vs));
        $this->VMG_SetValueIfChanged('VentilationsToday', (int) $vs['count']);
        $this->VMG_SetValueIfChanged('VentilationDurationToday', round(((int) $vs['seconds']) / 60, 2));
        $status = self::VENT_STATUS_NOT_NEEDED;
        if ($vs['enough'] ?? false) {
            $status = self::VENT_STATUS_DONE;
        } elseif ($vs['elevated'] ?? false) {
            $status = self::VENT_STATUS_PENDING;
        }
        $this->VMG_SetValueIfChanged('VentilationStatusToday', $status);
    }

    /** Tagesreset um 0:00 Uhr */
    private function DailyReset()
    {
        if ($this->HasWindowConditions() == false || IPS_SemaphoreEnter($this->SemaphoreID . '_vent', self::SEMAPHORE_TIMEOUT) == false) {
            $this->VMG_MaintainTimer('DailyReset', 0);
            return;
        }
        $this->SaveVentilationState($this->GetVentilationState());
        IPS_SemaphoreLeave($this->SemaphoreID . '_vent');
        $this->VMG_MaintainTimer('DailyReset', $this->MsecUntilMidnight());
    }

    /**
     * "Ausreichend gelüftet": empfohlene Stoßlüftungsdauer bei offenem Fenster erreicht
     * oder Feuchte-Kriterium von "Lüften fertig" erfüllt (70 % des Feuchteüberschusses abgeführt)
     */
    private function CheckVentilationSufficient(array &$vs, ?array $v = null)
    {
        $since = (int) ($vs['openSince'] ?? 0);
        if ($since == 0 || ($vs['reached'] ?? false)) {
            return;
        }
        $elapsed = time() - $since;
        $ok = false;
        $te = $this->ReadFloatVar('outside_temp_varID');
        if (($vs['wasOpen'] ?? false) && $te !== null && $elapsed >= VMGBuildingPhysics::RecommendedVentilationDuration($te) * 60) {
            $ok = true;
        }
        if ($ok == false && $v !== null && $elapsed >= 180 && isset($v['AbsStart'], $v['IndoorAbsoluteHumidity'], $v['OutsideAbsoluteHumidity'])) {
            $surplus = $v['AbsStart'] - $v['OutsideAbsoluteHumidity'];
            $ok = $surplus > 1.0 && $v['AbsStart'] - $v['IndoorAbsoluteHumidity'] >= 0.7 * $surplus;
        }
        if ($ok) {
            $vs['reached'] = true;
            if (($vs['enough'] ?? false) == false) {
                $vs['enough'] = true;
                $this->VMG_AddModuleActivity('Heute ausreichend gelüftet');
            }
        }
    }

    /** Fensterzustand auswerten: Lüftungsbeginn merken, beim Schließen zählen */
    private function TrackVentilation(int $closure)
    {
        if ($this->HasWindowConditions() == false || IPS_SemaphoreEnter($this->SemaphoreID . '_vent', self::SEMAPHORE_TIMEOUT) == false) {
            return;
        }
        $vs = $this->GetVentilationState();
        $now = time();
        $since = (int) ($vs['openSince'] ?? 0);
        $msg = '';
        if ($closure != self::CLOSURE_CLOSE) {
            if ($since == 0) {
                $vs['openSince'] = $now;
                $vs['reached'] = false;
                $vs['wasOpen'] = false;
                $vs['tooLong'] = false;
                $rh = $this->ReadFloatVar('indoor_hum_varID');
                if ($rh !== null) {
                    $vs['rhStart'] = $rh;
                } else {
                    unset($vs['rhStart']);
                }
                $this->Log('vent', ($closure == self::CLOSURE_TILT ? 'Fenster gekippt' : 'Fenster geöffnet')
                    . ($rh !== null ? ' (Raumfeuchte ' . $this->Num($rh, 0) . ' %)' : ''));
            }
            if ($closure == self::CLOSURE_OPEN) {
                $vs['wasOpen'] = true;
            }
        } elseif ($since > 0) {
            $this->CheckVentilationSufficient($vs);
            $dur = max(0, $now - $since);
            $minSec = max(0, $this->ReadPropertyInteger('vent_min_duration')) * 60;
            if ($dur >= $minSec) {
                $vs['count'] = (int) $vs['count'] + 1;
                $vs['seconds'] = (int) $vs['seconds'] + $dur;
                $vs['lastEnd'] = $now;
                $vs['overdueNotified'] = false;
                $vs['overdueSpoken'] = false;
                $this->VMG_SetValueIfChanged('LastVentilation', $since);
                $this->VMG_SetValueIfChanged('LastVentilationDuration', round($dur / 60, 2));
                $msg = sprintf('Lüftung gezählt: %s Uhr, %.2f min (heute %d)', date('H:i', $since), $dur / 60, $vs['count']);
                $rh = $this->ReadFloatVar('indoor_hum_varID');
                $this->Log('vent', 'Fenster geschlossen nach ' . $this->Num($dur / 60, 1) . ' min'
                    . (isset($vs['rhStart']) && $rh !== null ? ', Raumfeuchte ' . $this->Num((float) $vs['rhStart'], 0) . ' → ' . $this->Num($rh, 0) . ' %' : '')
                    . ' (' . (int) $vs['count'] . '. Lüftung heute)');
            } else {
                $msg = sprintf('Fenster nur %.2f min offen, nicht als Lüftung gezählt', $dur / 60);
                $this->Log('vent', 'Fenster nach ' . $this->Num($dur / 60, 1) . ' min geschlossen (kürzer als ' . $this->ReadPropertyInteger('vent_min_duration') . ' min, nicht gezählt)');
            }
            unset($vs['rhStart']);
            $vs['openSince'] = 0;
            $vs['reached'] = false;
            $vs['wasOpen'] = false;
            $vs['tooLong'] = false;
            $this->VMG_SetValueIfChanged('WindowOpenTooLong', false);
        }
        $this->SaveVentilationState($vs);
        IPS_SemaphoreLeave($this->SemaphoreID . '_vent');
        if ($msg != '') {
            $this->SendDebug(__FUNCTION__, $msg, 0);
            $this->VMG_AddModuleActivity($msg);
        }
    }

    /**
     * Zyklisch (Berechnungsintervall): "ausreichend gelüftet", "Fenster zu lange offen", "Lange nicht gelüftet".
     * Liefert die auszulösenden Benachrichtigungsgründe.
     */
    private function UpdateVentilationReminders(array $v, int $closure, bool $suspended): array
    {
        if ($this->HasWindowConditions() == false || IPS_SemaphoreEnter($this->SemaphoreID . '_vent', self::SEMAPHORE_TIMEOUT) == false) {
            return [];
        }
        $vs = $this->GetVentilationState();
        $now = time();
        $reasons = [];
        $speak = [];
        $hasEcho = $this->GetJsonProperty('tts_devices') != [];
        $since = (int) ($vs['openSince'] ?? 0);

        $this->CheckVentilationSufficient($vs, $v);

        // Feuchte heute erhöht? (gleiche Schwellen wie "Lüften empfohlen": Raumfeuchte über Richtwert oder Wandfeuchte ab Stufe "Erhöht")
        if (($vs['elevated'] ?? false) == false && $closure == self::CLOSURE_CLOSE
            && ((isset($v['IndoorHumidity']) && $v['IndoorHumidity'] > $this->GetIndoorHumidityMax())
                || (isset($v['WallSurfaceHumidity']) && $v['WallSurfaceHumidity'] >= $this->ReadPropertyFloat('mold_warn_humidity')))) {
            $vs['elevated'] = true;
            if (($vs['enough'] ?? false) == false) {
                $this->VMG_AddModuleActivity(sprintf('Feuchte erhöht (%.2f %%), Lüften heute noch offen', $v['IndoorHumidity'] ?? 0));
            }
        }

        // Fenster zu lange offen/gekippt (nur in der Heizperiode, einmal je Lüftung)
        $tooLong = false;
        $limitMin = $this->ReadPropertyInteger('open_too_long');
        $heating = isset($v['OutsideTemperature']) && $v['OutsideTemperature'] < $this->ReadPropertyFloat('heating_limit');
        if ($limitMin > 0 && $closure != self::CLOSURE_CLOSE && $since > 0 && $heating && $now - $since >= $limitMin * 60) {
            $tooLong = true;
            if (($vs['tooLong'] ?? false) == false) {
                $vs['tooLong'] = true;
                $this->VMG_AddModuleActivity(sprintf('Fenster seit %d min offen (Heizperiode)', round(($now - $since) / 60)));
                $this->Log('warn', sprintf('Fenster seit %d min offen, bitte schließen (Heizperiode)', round(($now - $since) / 60)));
                if ($suspended == false) {
                    $reasons[] = 'WindowOpenTooLong';
                    if ($hasEcho && $this->ReadPropertyBoolean('tts_on_too_long')) {
                        $speak[] = $this->BuildSpeechText($this->ReadPropertyString('tts_text_too_long'), $v, $since);
                    }
                }
            }
        }
        $this->VMG_SetValueIfChanged('WindowOpenTooLong', $tooLong);

        // Lange nicht gelüftet: seit X Stunden keine gezählte Lüftung und Raumfeuchte über dem Richtwert
        $overdue = false;
        $hours = $this->ReadPropertyInteger('overdue_hours');
        $lastEnd = (int) $vs['lastEnd'];
        if ($hours > 0 && $closure == self::CLOSURE_CLOSE && isset($v['IndoorHumidity'])
            && $now - $lastEnd >= $hours * 3600 && $v['IndoorHumidity'] > $this->GetIndoorHumidityMax()) {
            $overdue = true;
            if (($vs['overdueNotified'] ?? false) == false) {
                $vs['overdueNotified'] = true;
                $this->VMG_AddModuleActivity(sprintf('Lange nicht gelüftet (seit %d h, Raumfeuchte %.2f %%)', intdiv($now - $lastEnd, 3600), $v['IndoorHumidity']));
                $this->Log('warn', 'Lange nicht gelüftet: seit ' . intdiv($now - $lastEnd, 3600) . ' h, Raumfeuchte ' . $this->Num($v['IndoorHumidity'], 0) . ' %');
                if ($suspended == false) {
                    $reasons[] = 'VentilationOverdue';
                }
            }
            // Ansage einmal je Zeitraum; fällt sie in die Ruhezeit, kommt sie danach
            if (($vs['overdueSpoken'] ?? false) == false && $suspended == false && $this->IsQuietTime() == false) {
                $vs['overdueSpoken'] = true;
                if ($hasEcho && $this->ReadPropertyBoolean('tts_on_overdue')) {
                    $text = $this->BuildSpeechText($this->ReadPropertyString('tts_text_overdue'), $v, 0);
                    $speak[] = strtr($text, ['{hours}' => (string) intdiv($now - $lastEnd, 3600)]);
                }
            }
        }
        $this->VMG_SetValueIfChanged('VentilationOverdue', $overdue);

        $this->SaveVentilationState($vs);
        IPS_SemaphoreLeave($this->SemaphoreID . '_vent');

        foreach ($speak as $text) {
            $this->Speak($text);
        }
        return $reasons;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Protokoll
    // ------------------------------------------------------------------------------------------------------------

    /** Kategorien: Kennung => [Bezeichnung, Farbe, Schalter-Eigenschaft ('' = immer)] */
    private function LogCategories(): array
    {
        return [
            'vent'    => ['Lüftung', '#2563eb', 'log_vent'],
            'advice'  => ['Empfehlung', '#16a34a', 'log_advice'],
            'warn'    => ['Warnung', '#ea8a0c', 'log_warn'],
            'mold'    => ['Schimmel', '#9333ea', 'log_mold'],
            'control' => ['Steuerung', '#0d9488', 'log_control'],
            'speech'  => ['Ansage', '#6b7280', 'log_speech'],
            'error'   => ['Fehler', '#dc2626', ''],
        ];
    }

    /** Eintrag ins Protokoll; Fehler werden immer protokolliert */
    private function Log(string $cat, string $msg)
    {
        $cats = $this->LogCategories();
        $prop = $cats[$cat][2] ?? '';
        if ($cat != 'error') {
            if ($this->ReadPropertyBoolean('with_log') == false || ($prop != '' && $this->ReadPropertyBoolean($prop) == false)) {
                return;
            }
        }
        $this->SendDebug(__FUNCTION__, '[' . $cat . '] ' . $msg, 0);
        if (IPS_SemaphoreEnter($this->SemaphoreID . '_log', 2000) == false) {
            return;
        }
        $list = $this->GetJsonAttribute('protocol');
        array_unshift($list, ['ts' => time(), 'cat' => $cat, 'msg' => $msg]);
        $max = min(500, max(10, $this->ReadPropertyInteger('log_max')));
        $list = array_slice($list, 0, $max);
        $this->WriteAttributeString('protocol', json_encode($list));
        IPS_SemaphoreLeave($this->SemaphoreID . '_log');
        $this->RenderProtocol($list);
    }

    /** Protokoll als HTML-Tabelle in die Variable "Protokoll" schreiben (neueste oben) */
    private function RenderProtocol(array $list)
    {
        if ($this->ReadPropertyBoolean('with_log') == false || $this->VarID('Protocol') == false) {
            return;
        }
        $cats = $this->LogCategories();
        $max = min(500, max(10, $this->ReadPropertyInteger('log_max')));
        $rows = '';
        foreach (array_slice($list, 0, $max) as $e) {
            $cat = (string) ($e['cat'] ?? '');
            [$label, $color] = $cats[$cat] ?? [$cat, '#6b7280'];
            $bg = $cat == 'error' ? 'background:rgba(220,38,38,0.12);' : '';
            $rows .= '<tr style="' . $bg . 'border-top:1px solid rgba(128,128,128,0.25)">'
                . '<td style="padding:4px 8px;white-space:nowrap;opacity:0.75">' . date('d.m. H:i', (int) ($e['ts'] ?? 0)) . '</td>'
                . '<td style="padding:4px 8px"><span style="display:inline-block;padding:1px 8px;border-radius:10px;font-size:0.8em;font-weight:600;color:#fff;background:' . $color . '">'
                . htmlspecialchars($label) . '</span></td>'
                . '<td style="padding:4px 8px;width:100%">' . htmlspecialchars((string) ($e['msg'] ?? '')) . '</td></tr>';
        }
        $html = $rows == ''
            ? '<div style="padding:6px 8px;opacity:0.6">Noch keine Einträge</div>'
            : '<table style="width:100%;border-collapse:collapse;font-size:0.9em">' . $rows . '</table>';
        $this->VMG_SetValueIfChanged('Protocol', $html);
    }

    /** Auslöser einer Schaltaktion (Wochenplan, Ereignis, Visualisierung, Skript) als Text, '' wenn unbekannt */
    private function TriggerSourceText(): string
    {
        $ips = $_IPS ?? ($GLOBALS['_IPS'] ?? []);
        if (is_array($ips) == false) {
            return '';
        }
        $eventID = (int) ($ips['EVENT'] ?? 0);
        if ($eventID > 0 && @IPS_EventExists($eventID)) {
            $event = IPS_GetEvent($eventID);
            $kind = ((int) ($event['EventType'] ?? -1)) == 2 ? 'Wochenplan' : 'Ereignis';
            return ' (durch ' . $kind . ' „' . IPS_GetName($eventID) . '“)';
        }
        $sender = (string) ($ips['SENDER'] ?? '');
        if ($sender == '') {
            return '';
        }
        if (stripos($sender, 'WebFront') !== false || stripos($sender, 'Visu') !== false || stripos($sender, 'Tile') !== false || stripos($sender, 'Console') !== false) {
            return ' (von Hand)';
        }
        if (stripos($sender, 'Alexa') !== false || stripos($sender, 'HomeKit') !== false || stripos($sender, 'Google') !== false) {
            return ' (per Sprachsteuerung)';
        }
        if (stripos($sender, 'Timer') !== false || stripos($sender, 'Event') !== false) {
            return ' (durch Zeitplan)';
        }
        return ' (durch Skript)';
    }

    /** Zahl im deutschen Format, null => "–" */
    private function Num(?float $v, int $digits): string
    {
        return $v === null ? '–' : number_format($v, $digits, ',', '.');
    }

    private function ShortText(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($text)));
        return mb_strlen($text) > 160 ? mb_substr($text, 0, 157) . '…' : $text;
    }

    /** Skriptausgabe enthält eine PHP-Fehlermeldung? */
    private function OutputHasError($r): bool
    {
        return is_string($r) && preg_match('/(Fatal error|Parse error|Warning|Error|Exception)\s*:/i', $r) === 1;
    }

    private function NotificationReasonText(string $reason): string
    {
        $map = [
            'Duration'                 => 'Fenster offen',
            'ReduceHumidityImpossible' => 'Entfeuchten durch Lüften nicht möglich',
            'VentilationDone'          => 'Lüften fertig',
            'MoldRisk'                 => 'Schimmelrisiko',
            'MoldCriticalDuration'     => 'Kritische Dauer an der Wand',
            'MoldLongTerm'             => 'Langzeitwarnung Schimmel',
            'HumidityPeak'             => 'Feuchtespitze',
            'SensorFault'              => 'Sensorproblem',
            'WindowOpenTooLong'        => 'Fenster zu lange offen',
            'VentilationOverdue'       => 'Lange nicht gelüftet',
        ];
        return $map[$reason] ?? $reason;
    }

    private function RiskNames(): array
    {
        return [
            self::RISK_NONE         => 'Keins',
            self::RISK_LOW          => 'Gering',
            self::RISK_ELEVATED     => 'Erhöht',
            self::RISK_HIGH         => 'Hoch',
            self::RISK_CONDENSATION => 'Tauwasser',
        ];
    }

    /** Hilfszustand des Protokolls lesen/schreiben (ohne Semaphore: Aufrufer sichert ab) */
    private function UpdateLogState(callable $fn)
    {
        if (IPS_SemaphoreEnter($this->SemaphoreID . '_logstate', 2000) == false) {
            return;
        }
        $ls = $this->GetJsonAttribute('logstate');
        $msgs = [];
        $fn($ls, $msgs);
        $this->WriteAttributeString('logstate', json_encode($ls));
        IPS_SemaphoreLeave($this->SemaphoreID . '_logstate');
        foreach ($msgs as [$cat, $msg]) {
            $this->Log($cat, $msg);
        }
    }

    /** Raumfeuchte über/wieder unter dem Richtwert (Hysterese 2 %-Punkte) */
    private function LogHumidityLimit(array $v)
    {
        $phi = $v['IndoorHumidity'] ?? null;
        if ($phi === null) {
            return;
        }
        $max = $this->GetIndoorHumidityMax();
        $this->UpdateLogState(function (array &$ls, array &$msgs) use ($phi, $max, $v) {
            $high = (bool) ($ls['humHigh'] ?? false);
            if ($high == false && $phi > $max) {
                $ls['humHigh'] = true;
                $msgs[] = ['warn', 'Raumfeuchte ' . $this->Num($phi, 0) . ' % über Richtwert ' . $this->Num($max, 0) . ' %'
                    . (isset($v['WallTemperature']) ? ' (Wand ' . $this->Num($v['WallTemperature'], 1) . ' °C)' : '')];
            } elseif ($high && $phi <= $max - 2) {
                $ls['humHigh'] = false;
                $msgs[] = ['warn', 'Raumfeuchte wieder unter Richtwert: ' . $this->Num($phi, 0) . ' % (Richtwert ' . $this->Num($max, 0) . ' %)'];
            }
        });
    }

    /** Wechsel der Lüftungsempfehlung protokollieren; muss 3 min stabil sein ("Lüften fertig" sofort) */
    private function LogAdviceChange(int $advice, array $v)
    {
        $this->UpdateLogState(function (array &$ls, array &$msgs) use ($advice, $v) {
            $logged = isset($ls['advice']) ? (int) $ls['advice'] : null;
            if ($advice == self::ADVICE_RUNNING || $advice === $logged) {
                $ls['advice'] = $advice == self::ADVICE_RUNNING ? self::ADVICE_RUNNING : $logged;
                unset($ls['pending'], $ls['pendingSince']);
                return;
            }
            if ($advice != self::ADVICE_CLOSE) {
                if (($ls['pending'] ?? null) !== $advice) {
                    $ls['pending'] = $advice;
                    $ls['pendingSince'] = time();
                    return;
                }
                if (time() - (int) $ls['pendingSince'] < 180) {
                    return;
                }
            }
            unset($ls['pending'], $ls['pendingSince']);
            $ls['advice'] = $advice;

            $rh = isset($v['IndoorHumidity']) ? 'Raumfeuchte ' . $this->Num($v['IndoorHumidity'], 0) . ' %' : '';
            $wall = isset($v['WallSurfaceHumidity']) ? ', Feuchte an der Wand ' . $this->Num($v['WallSurfaceHumidity'], 0) . ' %' : '';
            $spec = isset($v['IndoorSpecificHumidity'], $v['OutsideSpecificHumidity'])
                ? $this->Num($v['IndoorSpecificHumidity'], 1) . ' g/kg innen, ' . $this->Num($v['OutsideSpecificHumidity'], 1) . ' g/kg außen'
                : '';
            switch ($advice) {
                case self::ADVICE_RECOMMENDED:
                case self::ADVICE_URGENT:
                    $msgs[] = ['advice', ($advice == self::ADVICE_URGENT ? 'Lüften dringend: ' : 'Lüften empfohlen: ') . $rh . ' (Richtwert ' . $this->Num($this->GetIndoorHumidityMax(), 0) . ' %)' . $wall
                        . ($spec != '' ? ', außen trockener (' . $spec . ')' : '')];
                    break;
                case self::ADVICE_NOT_USEFUL:
                    $msgs[] = ['advice', 'Lüften nicht sinnvoll, außen feuchter' . ($spec != '' ? ' (' . $spec . ')' : '') . ($rh != '' ? ', ' . $rh : '')];
                    break;
                case self::ADVICE_CLOSE:
                    $vs = $this->GetJsonAttribute('ventilation');
                    $detail = isset($vs['rhStart'], $v['IndoorHumidity']) ? ': Raumfeuchte ' . $this->Num((float) $vs['rhStart'], 0) . ' → ' . $this->Num($v['IndoorHumidity'], 0) . ' %' : '';
                    $msgs[] = ['advice', 'Lüften fertig, Fenster schließen' . $detail];
                    break;
                case self::ADVICE_NONE:
                    if (in_array($logged, [self::ADVICE_RECOMMENDED, self::ADVICE_URGENT, self::ADVICE_NOT_USEFUL], true)) {
                        $msgs[] = ['advice', 'Lüften nicht mehr nötig' . ($rh != '' ? ' (' . $rh . ')' : '')];
                    }
                    break;
            }
        });
    }

    /** Tagesbilanz des abgelaufenen Tages (beim Tageswechsel um 0:00 Uhr) */
    private function LogDailySummary(array $vs)
    {
        $d = DateTime::createFromFormat('Ymd', (string) $vs['day']);
        $label = $d ? $d->format('d.m.') : (string) $vs['day'];
        $count = (int) ($vs['count'] ?? 0);
        $elevated = (bool) ($vs['elevated'] ?? false);
        $enough = (bool) ($vs['enough'] ?? false);
        $needed = $elevated && $enough == false;
        $cat = $needed && $this->ReadPropertyBoolean('log_warn') ? 'warn' : 'vent';
        if ($count == 0) {
            $this->Log($cat, 'Tagesbilanz ' . $label . ': heute nicht gelüftet' . ($needed ? ', obwohl die Raumfeuchte erhöht war' : ''));
            return;
        }
        $status = $enough ? 'ausreichend gelüftet' : ($elevated ? 'nicht ausreichend gelüftet' : 'Lüften war nicht nötig');
        $this->Log($cat, 'Tagesbilanz ' . $label . ': ' . $count . ($count == 1 ? ' Lüftung, ' : ' Lüftungen, ')
            . $this->Num(((int) ($vs['seconds'] ?? 0)) / 60, 0) . ' min, ' . $status);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Variablengruppen: Dummy-Instanzen unter der Instanz, die Variablen liegen direkt darin (keine Links, nichts ausgeblendet)
    // ------------------------------------------------------------------------------------------------------------

    private const DUMMY_MODULE_GUID = '{485D0419-BE97-4548-AA9C-C083EB82E61E}';

    /** Dummy-Ident => [Name, Position, Variablen-Idents]; nicht genannte Variablen bleiben direkt an der Instanz */
    private function DummyGroups(): array
    {
        return [
            'DummyProtocol'    => ['Protokoll', 100, ['Protocol']],
            'DummyVentilation' => ['Lüftung heute', 101, [
                'VentilationsToday', 'LastVentilation', 'LastVentilationDuration', 'VentilationDurationToday',
                'RecommendedVentilationDuration', 'VentilationStatusToday', 'TriggerTime',
            ]],
            'DummyWarnings' => ['Warnungen', 102, [
                'WindowOpenTooLong', 'VentilationOverdue', 'HumidityPeak', 'LongTermMoldWarning',
            ]],
            'DummyMold' => ['Schimmelschutz (Wand)', 103, [
                'WallTemperature', 'WallSurfaceHumidity', 'TF60', 'TF70', 'TF80', 'MoldSafetyMargin', 'MaxIndoorHumidity',
                'TemperatureFactor', 'MinimumInsulation', 'CriticalHours24h', 'CriticalHours7d', 'CriticalDays7d',
            ]],
            'DummyHumidity' => ['Feuchte & Taupunkt', 104, [
                'IndoorDewpoint', 'IndoorAbsoluteHumidity', 'IndoorSpecificHumidity', 'OutsideDewpoint',
                'OutsideAbsoluteHumidity', 'OutsideSpecificHumidity', 'HumidityDifference', 'ReduceHumidityPossible',
            ]],
            'DummySensors' => ['Messwerte', 105, []], // Links auf die Sensoren (MaintainSensorLinks)
            'DummyEnergy'  => ['Energie', 106, [
                'HeatLossPower', 'HeatLossEnergyVentilation', 'HeatLossEnergyToday',
            ]],
        ];
    }

    private function DummyOfIdent(string $ident): string
    {
        foreach ($this->DummyGroups() as $d => $def) {
            if (in_array($ident, $def[2])) {
                return $d;
            }
        }
        return '';
    }

    private function GetDummy(string $dIdent): int
    {
        $id = @IPS_GetObjectIDByIdent($dIdent, $this->InstanceID);
        return ($id !== false && $id > 0 && IPS_InstanceExists($id)) ? (int) $id : 0;
    }

    /** Dummy-Instanz holen bzw. anlegen (nur wenn der Kernel bereit ist); 0 = (noch) nicht vorhanden */
    private function EnsureDummy(string $dIdent): int
    {
        $id = $this->GetDummy($dIdent);
        if ($id > 0 || IPS_GetKernelRunlevel() != KR_READY) {
            return $id;
        }
        [$name, $pos] = $this->DummyGroups()[$dIdent];
        $id = IPS_CreateInstance(self::DUMMY_MODULE_GUID);
        IPS_SetParent($id, $this->InstanceID);
        IPS_SetIdent($id, $dIdent);
        IPS_SetName($id, $name); // Name nur beim Anlegen, eigene Umbenennung bleibt erhalten
        IPS_SetPosition($id, $pos);
        return $id;
    }

    private function GroupingActive(): bool
    {
        return $this->ReadPropertyBoolean('group_variables');
    }

    /** ID einer Modulvariable, egal ob direkt an der Instanz oder in ihrer Dummy-Instanz; 0 = nicht vorhanden */
    private function VarID(string $ident): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id !== false && $id > 0 && IPS_VariableExists($id)) {
            return (int) $id;
        }
        $d = $this->DummyOfIdent($ident);
        if ($d != '') {
            $dummy = $this->GetDummy($d);
            if ($dummy > 0) {
                $id = @IPS_GetObjectIDByIdent($ident, $dummy);
                if ($id !== false && $id > 0 && IPS_VariableExists($id)) {
                    return (int) $id;
                }
            }
        }
        return 0;
    }

    private function VarGet(string $ident)
    {
        $id = $this->VarID($ident);
        if ($id == 0) {
            $this->SendDebug(__FUNCTION__, 'Variable ' . $ident . ' fehlt', 0);
            return null;
        }
        return GetValue($id);
    }

    private function VarSet(string $ident, $value)
    {
        $id = $this->VarID($ident);
        if ($id == 0) {
            $this->SendDebug(__FUNCTION__, 'Variable ' . $ident . ' fehlt', 0);
            return;
        }
        if (IPS_GetParent($id) == $this->InstanceID) {
            $this->SetValue($ident, $value);
        } else {
            SetValue($id, $value);
        }
    }

    /**
     * Wie MaintainVariable, legt Variablen einer Gruppe aber in der Dummy-Instanz an bzw. verschiebt sie dorthin.
     * Beim Verschieben bleiben ID und Archivdaten erhalten.
     */
    private function VarMaintain(string $ident, string $name, int $type, string $profile, int $pos, bool $keep)
    {
        $dIdent = $this->DummyOfIdent($ident);
        $vid = $this->VarID($ident);
        $onInstance = $vid > 0 && IPS_GetParent($vid) == $this->InstanceID;

        // Variable gehört direkt an die Instanz (keine Gruppe oder Gruppierung aus)
        if ($dIdent == '' || $this->GroupingActive() == false) {
            if ($vid > 0 && $onInstance == false) {
                if ($keep && @IPS_SetParent($vid, $this->InstanceID) && IPS_GetParent($vid) == $this->InstanceID) {
                    // zurück an die Instanz verschoben, MaintainVariable übernimmt sie wieder
                } else {
                    $value = GetValue($vid);
                    IPS_DeleteVariable($vid);
                    $this->MaintainVariable($ident, $name, $type, $profile, $pos, $keep);
                    if ($keep && IPS_GetVariable($this->VarID($ident))['VariableType'] == $type) {
                        $this->SetValue($ident, $value);
                    }
                    return;
                }
            }
            $this->MaintainVariable($ident, $name, $type, $profile, $pos, $keep);
            return;
        }

        // Variable gehört in eine Dummy-Instanz
        if ($keep == false) {
            if ($vid > 0) {
                if ($onInstance) {
                    $this->MaintainVariable($ident, $name, $type, $profile, $pos, false);
                } else {
                    IPS_DeleteVariable($vid);
                }
            }
            return;
        }
        $dummy = $this->EnsureDummy($dIdent);
        if ($dummy == 0) {
            // Kernel startet noch: vorerst an der Instanz lassen, umgezogen wird beim nächsten Übernehmen bzw. nach dem Start
            if ($vid == 0) {
                $this->MaintainVariable($ident, $name, $type, $profile, $pos, true);
            }
            return;
        }
        if ($vid > 0 && IPS_GetVariable($vid)['VariableType'] != $type) {
            if ($onInstance) {
                $this->MaintainVariable($ident, $name, $type, $profile, $pos, false);
            } else {
                IPS_DeleteVariable($vid);
            }
            $vid = 0;
            $onInstance = false;
        }
        $copyValue = null;
        if ($vid > 0 && $onInstance) {
            if ((@IPS_SetParent($vid, $dummy) && IPS_GetParent($vid) == $dummy) == false) {
                // Symcon erlaubt das Verschieben nicht: neu anlegen und Wert übernehmen
                $copyValue = GetValue($vid);
                $this->MaintainVariable($ident, $name, $type, $profile, $pos, false);
                $vid = 0;
            }
        }
        if ($vid == 0) {
            $vid = IPS_CreateVariable($type);
            IPS_SetParent($vid, $dummy);
            IPS_SetIdent($vid, $ident);
            IPS_SetName($vid, $name);
            IPS_SetPosition($vid, $pos);
            if ($copyValue !== null) {
                SetValue($vid, $copyValue);
            }
        }
        if (IPS_GetVariable($vid)['VariableCustomProfile'] != $profile) {
            IPS_SetVariableCustomProfile($vid, $profile);
        }
    }

    private function SensorLinksWanted(): bool
    {
        if ($this->ReadPropertyBoolean('show_sensor_links') == false) {
            return false;
        }
        foreach (['indoor_temp_varID', 'indoor_hum_varID', 'outside_temp_varID', 'outside_hum_varID'] as $prop) {
            if ($this->VMG_VariableIsValid($this->ReadPropertyInteger($prop))) {
                return true;
            }
        }
        return false;
    }

    /** Ordner (Kategorie) aus Version 1.3 */
    private function GetOldGroupCategory(string $ident): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        return ($id !== false && $id > 0 && IPS_CategoryExists($id)) ? (int) $id : 0;
    }

    /** Nach MaintainVariables: Sensor-Links, Aufräumen von Version 1.3, leere Dummy-Instanzen entfernen */
    private function MaintainGroups()
    {
        // Version 1.3: Ordner mit Links auf Variablen entfernen, ausgeblendete Variablen wieder einblenden
        $oldCats = ['GroupVentilation', 'GroupWarnings', 'GroupMold', 'GroupHumidity', 'GroupSensors', 'GroupEnergy', 'GroupControl'];
        foreach ($oldCats as $g) {
            $cid = $this->GetOldGroupCategory($g);
            if ($cid == 0) {
                continue;
            }
            foreach (IPS_GetChildrenIDs($cid) as $child) {
                if (strpos((string) IPS_GetObject($child)['ObjectIdent'], 'V_') === 0 && IPS_LinkExists($child)) {
                    IPS_DeleteLink($child);
                }
            }
        }
        foreach ($this->GetJsonAttribute('grouped') as $ident) {
            $vid = $this->VarID((string) $ident);
            if ($vid > 0 && IPS_GetObject($vid)['ObjectIsHidden']) {
                IPS_SetHidden($vid, false);
            }
        }
        $this->WriteAttributeString('grouped', json_encode([]));

        if ($this->GroupingActive() && $this->SensorLinksWanted()) {
            $this->EnsureDummy('DummySensors');
        }
        $this->MaintainSensorLinks();

        foreach ($oldCats as $g) {
            $cid = $this->GetOldGroupCategory($g);
            if ($cid > 0 && IPS_GetChildrenIDs($cid) == []) {
                IPS_DeleteCategory($cid);
            }
        }
        foreach (array_keys($this->DummyGroups()) as $d) {
            $id = $this->GetDummy($d);
            if ($id > 0 && IPS_GetChildrenIDs($id) == []) {
                IPS_DeleteInstance($id);
            }
        }
    }
}
