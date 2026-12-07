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

        $this->RegisterAttributeString('state', json_encode([]));
        $this->RegisterAttributeString('climate', json_encode([]));
        $this->RegisterAttributeString('activity', json_encode([]));
        $this->RegisterAttributeString('calibration', json_encode([]));
        $this->RegisterAttributeString('announce', json_encode([]));

        $this->RegisterTimer('CheckTimer', 0, 'IPS_RequestAction(' . $this->InstanceID . ', "CheckTimer", "");');
        $this->RegisterTimer('ClimateTimer', 0, 'IPS_RequestAction(' . $this->InstanceID . ', "UpdateClimate", "");');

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
        return $this->GetJsonProperty('open_conditions') != [] || $this->GetJsonProperty('tilt_conditions') != [];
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
            $r[] = $this->Translate('Nothing to do: define a window condition or activate at least one function');
        }

        $required = [];
        if ($with_reduce_humidity) {
            $required['Reduce humidity possible'] = ['outside_temp_varID', 'outside_hum_varID', 'indoor_temp_varID', 'indoor_hum_varID'];
        }
        if ($with_mold_protection) {
            $fields = ['indoor_temp_varID', 'indoor_hum_varID'];
            $wall_mode = $this->ReadPropertyInteger('wall_mode');
            if ($wall_mode == self::WALL_MODE_SENSOR) {
                $fields[] = 'wall_temp_varID';
            } else {
                $fields[] = 'outside_temp_varID';
            }
            $required['Mold protection'] = $fields;
        }
        if ($with_advice) {
            $required['Ventilation advice'] = ['indoor_temp_varID', 'indoor_hum_varID'];
        }
        if ($with_energy) {
            $required['Ventilation heat loss'] = ['outside_temp_varID', 'indoor_temp_varID'];
        }
        $captions = [
            'outside_temp_varID' => 'Outside temperature',
            'outside_hum_varID'  => 'Outside humidity',
            'indoor_temp_varID'  => 'Indoor temperature',
            'indoor_hum_varID'   => 'Indoor humidity',
            'wall_temp_varID'    => 'Wall surface temperature (sensor)',
        ];
        foreach ($required as $function => $fields) {
            foreach ($fields as $field) {
                if ($this->VMG_VariableIsValid($this->ReadPropertyInteger($field)) == false) {
                    $r[] = $this->VMG_TranslateFormat('Function "{function}" requires field "{field}"', [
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
                        $r[] = $this->Translate('U-value of the outer wall must be between 0 and 5.8 W/m²K');
                    }
                    break;
                case self::WALL_MODE_RT:
                    if ($this->CalcWallFRsi() === null) {
                        $r[] = $this->Translate('Thermal resistance RT of the outer wall must be greater than 0.17 m²K/W (Rsi + Rse)');
                    }
                    break;
                case self::WALL_MODE_MEASURED:
                    if ($this->CalcWallFRsi() === null) {
                        $r[] = $this->Translate('Wall model "measurement": please take over a wall temperature measurement (wall calibration)');
                    }
                    break;
                case self::WALL_MODE_FRSI:
                    $f = $this->ReadPropertyFloat('wall_frsi');
                    if ($f <= 0 || $f >= 1) {
                        $r[] = $this->Translate('Temperature factor fRsi must be between 0 and 1');
                    }
                    break;
            }
            if ($this->ReadPropertyFloat('mold_warn_humidity') >= $this->ReadPropertyFloat('mold_alarm_humidity')) {
                $r[] = $this->Translate('Warning threshold must be lower than alarm threshold');
            }
        }

        if ($this->GetJsonProperty('tts_devices') != [] && $with_advice == false) {
            $r[] = $this->Translate('Announcements require the ventilation advice to be activated');
        }

        if ($with_energy && $this->GetRoomVolume() <= 0) {
            $r[] = $this->Translate('Room area and room height must be greater than 0');
        }

        $max_repetitions = $this->ReadPropertyInteger('max_repetitions');
        if ($max_repetitions != 0) {
            if ($this->ReadPropertyInteger('pause_value') == 0 && $this->VMG_VariableIsValid($this->ReadPropertyInteger('pause_varID')) == false) {
                $r[] = $this->Translate('Number of repetitions is configured, but neither a fixed value nor the variable');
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

        if ($this->CheckModuleConfiguration() != []) {
            $this->StopVentilation('invalid configuration');
            $this->VMG_MaintainTimer('ClimateTimer', 0);
            $this->VMG_MaintainStatus(self::IS_INVALIDCONFIG);
            return;
        }

        if ($this->ReadPropertyBoolean('module_disable')) {
            $this->StopVentilation('instance disabled');
            $this->VMG_MaintainTimer('ClimateTimer', 0);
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

        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->RestoreState();
            $this->CheckConditions();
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
            ['Value' => false, 'Name' => 'No'],
            ['Value' => true, 'Name' => 'Yes'],
        ]);
        $this->VMG_MaintainProfile('VMG.ReduceHumidityPossible', VARIABLETYPE_BOOLEAN, '', '', 0, 0, 0, 0, 'Window', [
            ['Value' => false, 'Name' => 'No', 'Color' => 0xFF8000],
            ['Value' => true, 'Name' => 'Yes', 'Color' => 0x00A000],
        ]);
        $this->VMG_MaintainProfile('VMG.MinimumInsulation', VARIABLETYPE_BOOLEAN, '', '', 0, 0, 0, 0, 'Shutter', [
            ['Value' => false, 'Name' => 'not fulfilled', 'Color' => 0xE00000],
            ['Value' => true, 'Name' => 'fulfilled', 'Color' => 0x00A000],
        ]);
        $this->VMG_MaintainProfile('VMG.Alert', VARIABLETYPE_BOOLEAN, '', '', 0, 0, 0, 0, 'Warning', [
            ['Value' => false, 'Name' => 'No', 'Color' => 0x00A000],
            ['Value' => true, 'Name' => 'Active', 'Color' => 0xFF6000],
        ]);
        $this->VMG_MaintainProfile('VMG.SensorStatus', VARIABLETYPE_INTEGER, '', '', 0, 2, 0, 0, 'Network', [
            ['Value' => self::SENSOR_OK, 'Name' => 'OK', 'Color' => 0x00A000],
            ['Value' => self::SENSOR_STALE, 'Name' => 'No update (failure)', 'Color' => 0xFF6000],
            ['Value' => self::SENSOR_IMPLAUSIBLE, 'Name' => 'Implausible value', 'Color' => 0xE00000],
        ]);
        $this->VMG_MaintainProfile('VMG.Days', VARIABLETYPE_INTEGER, '', $this->Translate(' days'), 0, 7, 1, 0, 'Calendar');
        $this->VMG_MaintainProfile('VMG.ClosureState', VARIABLETYPE_INTEGER, '', '', 0, 2, 0, 0, 'Window', [
            ['Value' => self::CLOSURE_CLOSE, 'Name' => 'Closed'],
            ['Value' => self::CLOSURE_TILT, 'Name' => 'Tilted'],
            ['Value' => self::CLOSURE_OPEN, 'Name' => 'Open'],
        ]);
        $this->VMG_MaintainProfile('VMG.MoldRisk', VARIABLETYPE_INTEGER, '', '', 0, 4, 0, 0, 'Warning', [
            ['Value' => self::RISK_NONE, 'Name' => 'None', 'Color' => 0x00A000],
            ['Value' => self::RISK_LOW, 'Name' => 'Low', 'Color' => 0x9ACD32],
            ['Value' => self::RISK_ELEVATED, 'Name' => 'Elevated', 'Color' => 0xFFC000],
            ['Value' => self::RISK_HIGH, 'Name' => 'High', 'Color' => 0xFF6000],
            ['Value' => self::RISK_CONDENSATION, 'Name' => 'Condensation', 'Color' => 0xE00000],
        ]);
        $this->VMG_MaintainProfile('VMG.VentilationAdvice', VARIABLETYPE_INTEGER, '', '', 0, 5, 0, 0, 'Ventilation', [
            ['Value' => self::ADVICE_NONE, 'Name' => 'Not necessary', 'Color' => 0x00A000],
            ['Value' => self::ADVICE_RECOMMENDED, 'Name' => 'Ventilation recommended', 'Color' => 0xFFC000],
            ['Value' => self::ADVICE_URGENT, 'Name' => 'Ventilation urgent', 'Color' => 0xE00000],
            ['Value' => self::ADVICE_NOT_USEFUL, 'Name' => 'Ventilation not useful (outside more humid)', 'Color' => 0x808080],
            ['Value' => self::ADVICE_RUNNING, 'Name' => 'Ventilation running', 'Color' => 0x3080FF],
            ['Value' => self::ADVICE_CLOSE, 'Name' => 'Close window', 'Color' => 0xFF6000],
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
        $this->MaintainVariable('ClosureState', $this->Translate('Window state'), VARIABLETYPE_INTEGER, 'VMG.ClosureState', 1, true);
        $this->MaintainVariable('TriggerTime', $this->Translate('Window opened at'), VARIABLETYPE_INTEGER, '~UnixTimestamp', 2, $hasWindows);
        $this->MaintainVariable('MonitorVentilation', $this->Translate('Monitor ventilation'), VARIABLETYPE_BOOLEAN, '~Switch', 3, $monitoring_control);
        $this->VMG_MaintainAction('MonitorVentilation', $monitoring_control);
        $this->MaintainVariable('SuspendNotification', $this->Translate('Suspend notification'), VARIABLETYPE_BOOLEAN, 'VMG.YesNo', 4, $notification_control);
        $this->VMG_MaintainAction('SuspendNotification', $notification_control);

        $this->MaintainVariable('SensorStatus', $this->Translate('Sensor status'), VARIABLETYPE_INTEGER, 'VMG.SensorStatus', 5, true);
        $this->MaintainVariable('HumidityPeak', $this->Translate('Humidity peak (e.g. shower) detected'), VARIABLETYPE_BOOLEAN, 'VMG.Alert', 13, $this->ReadPropertyBoolean('with_peak_detection'));
        $this->MaintainVariable('VentilationAdvice', $this->Translate('Ventilation advice'), VARIABLETYPE_INTEGER, 'VMG.VentilationAdvice', 10, $with_advice);
        $this->MaintainVariable('RecommendedVentilationDuration', $this->Translate('Recommended ventilation duration'), VARIABLETYPE_FLOAT, 'VMG.Minutes', 11, $with_advice);
        $this->MaintainVariable('ReduceHumidityPossible', $this->Translate('Reduce humidity possible'), VARIABLETYPE_BOOLEAN, 'VMG.ReduceHumidityPossible', 12, $with_reduce_humidity);

        $this->MaintainVariable('RiskOfMold', $this->Translate('Risk of mold'), VARIABLETYPE_INTEGER, 'VMG.MoldRisk', 20, $with_mold);
        $this->MaintainVariable('WallTemperature', $this->Translate('Wall surface temperature'), VARIABLETYPE_FLOAT, 'VMG.Temperature', 21, $with_mold);
        $this->MaintainVariable('WallSurfaceHumidity', $this->Translate('Relative humidity at wall surface'), VARIABLETYPE_FLOAT, 'VMG.Humidity', 22, $with_mold);
        $this->MaintainVariable('TF60', $this->Translate('TF60 (surface temperature at 60 % RH)'), VARIABLETYPE_FLOAT, 'VMG.Temperature', 23, $with_mold);
        $this->MaintainVariable('TF70', $this->Translate('TF70 (surface temperature at 70 % RH)'), VARIABLETYPE_FLOAT, 'VMG.Temperature', 24, $with_mold);
        $this->MaintainVariable('TF80', $this->Translate('TF80 (surface temperature at 80 % RH, mold limit)'), VARIABLETYPE_FLOAT, 'VMG.Temperature', 25, $with_mold);
        $this->MaintainVariable('MoldSafetyMargin', $this->Translate('Safety margin wall to TF80'), VARIABLETYPE_FLOAT, 'VMG.Kelvin', 26, $with_mold);
        $this->MaintainVariable('MaxIndoorHumidity', $this->Translate('Maximum indoor humidity (mold-safe)'), VARIABLETYPE_FLOAT, 'VMG.Humidity', 27, $with_mold);
        $this->MaintainVariable('TemperatureFactor', $this->Translate('Temperature factor fRsi'), VARIABLETYPE_FLOAT, 'VMG.Factor', 28, $with_mold);
        $this->MaintainVariable('MinimumInsulation', $this->Translate('Minimum thermal insulation DIN 4108-2 (fRsi >= 0.70)'), VARIABLETYPE_BOOLEAN, 'VMG.MinimumInsulation', 29, $with_mold);
        $this->MaintainVariable('CriticalHours24h', $this->Translate('Critical hours (24 h)'), VARIABLETYPE_FLOAT, 'VMG.Hours', 30, $with_mold);
        $this->MaintainVariable('CriticalHours7d', $this->Translate('Critical hours (7 days)'), VARIABLETYPE_FLOAT, 'VMG.Hours', 31, $with_mold);

        $this->MaintainVariable('CriticalDays7d', $this->Translate('Days with critical duration (7 days)'), VARIABLETYPE_INTEGER, 'VMG.Days', 32, $with_mold);
        $this->MaintainVariable('LongTermMoldWarning', $this->Translate('Long-term mold warning'), VARIABLETYPE_BOOLEAN, 'VMG.Alert', 33, $with_mold);

        $this->MaintainVariable('IndoorDewpoint', $this->Translate('Indoor dewpoint'), VARIABLETYPE_FLOAT, 'VMG.Dewpoint', 40, $with_calculations || $with_mold);
        $this->MaintainVariable('IndoorAbsoluteHumidity', $this->Translate('Indoor absolute humidity'), VARIABLETYPE_FLOAT, 'VMG.AbsoluteHumidity', 41, $with_calculations);
        $this->MaintainVariable('IndoorSpecificHumidity', $this->Translate('Indoor specific humidity'), VARIABLETYPE_FLOAT, 'VMG.SpecificHumidity', 42, $with_calculations);
        $this->MaintainVariable('OutsideDewpoint', $this->Translate('Outside dewpoint'), VARIABLETYPE_FLOAT, 'VMG.Dewpoint', 43, $with_calculations);
        $this->MaintainVariable('OutsideAbsoluteHumidity', $this->Translate('Outside absolute humidity'), VARIABLETYPE_FLOAT, 'VMG.AbsoluteHumidity', 44, $with_calculations);
        $this->MaintainVariable('OutsideSpecificHumidity', $this->Translate('Outside specific humidity'), VARIABLETYPE_FLOAT, 'VMG.SpecificHumidity', 45, $with_calculations);
        $this->MaintainVariable('HumidityDifference', $this->Translate('Drying potential (absolute humidity indoor - outside)'), VARIABLETYPE_FLOAT, 'VMG.HumidityDifference', 46, $with_calculations);

        $this->MaintainVariable('HeatLossPower', $this->Translate('Ventilation heat loss (current)'), VARIABLETYPE_FLOAT, 'VMG.Power', 50, $with_energy);
        $this->MaintainVariable('HeatLossEnergyVentilation', $this->Translate('Ventilation heat loss (current/last ventilation)'), VARIABLETYPE_FLOAT, 'VMG.Energy', 51, $with_energy);
        $this->MaintainVariable('HeatLossEnergyToday', $this->Translate('Ventilation heat loss (today)'), VARIABLETYPE_FLOAT, 'VMG.Energy', 52, $with_energy);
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
                $v = $this->Translate($v ? 'Yes' : 'No');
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
                'caption'  => 'Configuration errors',
                'expanded' => true,
                'items'    => $items,
            ]);
        }

        return json_encode($form);
    }

    private function ValueDescriptions(): array
    {
        return [
            'OutsideTemperature'             => ['Outside temperature', ' °C'],
            'OutsideHumidity'                => ['Outside humidity', ' %'],
            'OutsideDewpoint'                => ['Outside dewpoint', ' °C'],
            'OutsideAbsoluteHumidity'        => ['Outside absolute humidity', ' g/m³'],
            'OutsideSpecificHumidity'        => ['Outside specific humidity', ' g/kg'],
            'OutsideTemperatureSmoothed'     => ['Outside temperature smoothed (wall model)', ' °C'],
            'IndoorTemperature'              => ['Indoor temperature', ' °C'],
            'IndoorHumidity'                 => ['Indoor humidity', ' %'],
            'IndoorDewpoint'                 => ['Indoor dewpoint', ' °C'],
            'IndoorAbsoluteHumidity'         => ['Indoor absolute humidity', ' g/m³'],
            'IndoorSpecificHumidity'         => ['Indoor specific humidity', ' g/kg'],
            'HumidityDifference'             => ['Drying potential (absolute humidity indoor - outside)', ' g/m³'],
            'AirPressure'                    => ['Air pressure', ' hPa'],
            'TemperatureFactor'              => ['Temperature factor fRsi', ''],
            'WallRsi'                        => ['Internal surface resistance Rsi', ' m²K/W'],
            'WallTemperature'                => ['Wall surface temperature', ' °C'],
            'WallSurfaceHumidity'            => ['Relative humidity at wall surface', ' %'],
            'TF60'                           => ['TF60 (surface temperature at 60 % RH)', ' °C'],
            'TF70'                           => ['TF70 (surface temperature at 70 % RH)', ' °C'],
            'TF80'                           => ['TF80 (surface temperature at 80 % RH, mold limit)', ' °C'],
            'MoldSafetyMargin'               => ['Safety margin wall to TF80', ' K'],
            'MaxIndoorHumidity'              => ['Maximum indoor humidity (mold-safe)', ' %'],
            'ReduceHumidityPossible'         => ['Reduce humidity possible', ''],
            'RecommendedVentilationDuration' => ['Recommended ventilation duration', ' min'],
            'HeatLossPower'                  => ['Ventilation heat loss (current)', ' W'],
            'RoomVolume'                     => ['Room volume', ' m³'],
            'CriticalDays7d'                 => ['Days with critical duration (7 days)', ''],
            'HumidityPeak'                   => ['Humidity peak (e.g. shower) detected', ''],
            'SensorProblems'                 => ['Sensor problems', ''],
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
            case 'RestoreState':
                $this->RestoreState();
                $this->CheckConditions();
                return;
            case 'StopVentilation':
                $this->StopVentilation('instance disabled');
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
                $this->VMG_PopupMessage($ok ? $this->Translate('Test announcement sent') : $this->Translate('Test announcement failed (Echo Remote installed? Echo devices selected? Apply changes first.)'));
                return;
            case 'ApplyCalibration':
                $this->ApplyCalibration((float) $value);
                return;
            case 'ClearCalibration':
                $this->WriteAttributeString('calibration', json_encode([]));
                $this->VMG_AddModuleActivity('wall calibration deleted');
                $this->UpdateFormField('calib_info', 'caption', $this->CalibrationInfoText());
                IPS_ApplyChanges($this->InstanceID);
                return;
            case 'ResetStatistics':
                $this->WriteAttributeString('climate', json_encode([]));
                $this->VMG_AddModuleActivity('statistics reset');
                $this->UpdateClimate();
                return;
        }

        if ($this->GetStatus() == IS_INACTIVE) {
            $this->SendDebug(__FUNCTION__, 'instance inactive => skip ' . $ident, 0);
            return;
        }

        switch ($ident) {
            case 'MonitorVentilation':
                $this->SetValue($ident, (bool) $value);
                $this->CheckConditions();
                break;
            case 'SuspendNotification':
                $this->SetValue($ident, (bool) $value);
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
            $this->VMG_PopupMessage($this->Translate('Indoor and outside temperature sensors are required for the calibration'));
            return;
        }
        // bei aktivierter Glättung die geglättete Außentemperatur verwenden (Wandträgheit)
        $c = $this->GetJsonAttribute('climate');
        if ($this->ReadPropertyFloat('outside_temp_smoothing') > 0 && isset($c['teSmooth'])) {
            $te = (float) $c['teSmooth'];
        }
        $delta = $ti - $te;
        if ($delta < self::CALIB_MIN_DELTA) {
            $this->VMG_PopupMessage($this->VMG_TranslateFormat('Measurement not taken over: the temperature difference indoor/outside is only {d} K, at least {min} K are required (better {good} K). Please measure on a cold day.', [
                '{d}'    => number_format($delta, 2, ',', ''),
                '{min}'  => number_format(self::CALIB_MIN_DELTA, 0),
                '{good}' => number_format(self::CALIB_GOOD_DELTA, 0),
            ]));
            return;
        }
        if ($tsi <= $te || $tsi >= $ti) {
            $this->VMG_PopupMessage($this->Translate('Measurement not taken over: the wall temperature must be between outside and indoor temperature'));
            return;
        }
        $f = ($tsi - $te) / $delta;
        $rsiSpot = $this->ReadPropertyInteger('calib_spot') == self::WALL_SITUATION_DIN ? 0.25 : VMGBuildingPhysics::RSI_STANDARD;
        $r = $rsiSpot / (1 - $f) - $rsiSpot - VMGBuildingPhysics::RSE_STANDARD;
        if ($r <= 0) {
            $this->VMG_PopupMessage($this->Translate('Measurement not taken over: the measured wall temperature is implausibly low (check emissivity 0.95, measuring spot, sun/heating)'));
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
            $msg .= "\n" . $this->VMG_TranslateFormat('Note: temperature difference only {d} K, accuracy is limited. Repeat the measurement on a colder day.', ['{d}' => number_format($delta, 2, ',', '')]);
        }
        if ($this->ReadPropertyInteger('wall_mode') != self::WALL_MODE_MEASURED) {
            $msg .= "\n" . $this->Translate('To use the measurement, set the wall model to "Measurement (calibration with thermometer)".');
        }
        $this->VMG_AddModuleActivity('wall calibration: ' . str_replace("\n", ' ', $msg));
        $this->UpdateFormField('calib_info', 'caption', $this->CalibrationInfoText());
        $this->VMG_PopupMessage($msg);
        IPS_ApplyChanges($this->InstanceID);
    }

    private function CalibrationInfoText(): string
    {
        $cal = $this->GetJsonAttribute('calibration');
        if ($cal == []) {
            return $this->Translate('No measurement taken over yet.');
        }
        return $this->VMG_TranslateFormat('Measurement from {date}: wall {tsi} °C at indoor {ti} °C / outside {te} °C -> temperature factor {f}, U-value approx. {u} W/m²K', [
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
        if ($this->GetValue('ClosureState') != self::CLOSURE_CLOSE && $this->IsVentilationPhase($jstate)) {
            if ($jstate['step'] != 'delay') {
                $this->MonitorTemperature(true);
            }
            $due = (int) ($jstate['due'] ?? 0);
            if ($due > 0) {
                $sec = max($due - time(), 1);
                $this->VMG_MaintainTimer('CheckTimer', $sec * 1000);
                $msg = 'restored ventilation phase (step=' . $jstate['step'] . '), timer in ' . $sec . 's';
            } else {
                $msg = 'restored ventilation phase (step=' . $jstate['step'] . '), no timer';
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
            if (@$this->GetIDForIdent('TriggerTime')) {
                $this->SetValue('TriggerTime', 0);
            }
            $msg = $reason . ' => stopped ventilation phase';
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
            return $save;
        }
        $params = [
            'lower'      => $lower,
            'save'       => json_encode($save),
            'instanceID' => $this->InstanceID,
        ];
        $r = @IPS_RunScriptWaitEx($scriptID, $params);
        $this->SendDebug(__FUNCTION__, 'IPS_RunScriptWaitEx(' . $scriptID . ') => ' . print_r($r, true), 0);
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
                        }
                    }
                    break;
                case self::LOWERING_MODE_TRIGGER:
                    $val = $this->ReadPropertyInteger('lowering_trigger');
                    foreach (array_keys($save) as $id) {
                        $r = @RequestAction($id, $val);
                        $this->SendDebug(__FUNCTION__, 'RequestAction(' . $id . ', ' . $val . ') => ' . $this->VMG_bool2str($r), 0);
                    }
                    break;
                case self::LOWERING_MODE_SCRIPT:
                    $save = $this->RunLoweringScript(true, $save);
                    break;
            }
            $jstate['save'] = $save;
            $jstate['step'] = 'lowered';
            $jstate['repetition'] = 0;
        } else {
            $save = $jstate['save'] ?? [];
            switch ($lowering_mode) {
                case self::LOWERING_MODE_TEMP:
                case self::LOWERING_MODE_TRIGGER:
                    foreach ($save as $id => $val) {
                        $id = (int) $id;
                        if ($this->VMG_VariableIsValid($id) && GetValue($id) != $val) {
                            $r = @RequestAction($id, $val);
                            $this->SendDebug(__FUNCTION__, 'RequestAction(' . $id . ', ' . $val . ') => ' . $this->VMG_bool2str($r), 0);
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
        if ($this->GetJsonProperty('open_conditions') != []) {
            $is_open = IPS_IsConditionPassing($this->ReadPropertyString('open_conditions'));
            $conditionS .= 'open-conditions ' . ($is_open ? 'passed' : 'blocked');
        } else {
            $conditionS .= 'no open-conditions';
        }
        if ($this->GetJsonProperty('tilt_conditions') != []) {
            $is_tilt = IPS_IsConditionPassing($this->ReadPropertyString('tilt_conditions'));
            $conditionS .= ', tilt-conditions ' . ($is_tilt ? 'passed' : 'blocked');
        } else {
            $conditionS .= ', no tilt-conditions';
        }
        $closureState = $is_open ? self::CLOSURE_OPEN : ($is_tilt ? self::CLOSURE_TILT : self::CLOSURE_CLOSE);

        $oldClosureState = $this->GetValue('ClosureState');
        $oldTriggerTime = $this->GetValue('TriggerTime');
        $jstate = $this->GetJsonAttribute('state');

        $loweringEnabled = $this->ReadPropertyBoolean('monitoring_control') ? (bool) $this->GetValue('MonitorVentilation') : true;
        $outsideID = $this->ReadPropertyInteger('outside_temp_varID');
        if ($this->VMG_VariableIsValid($outsideID) && $this->ReadPropertyFloat('heating_limit') < (float) GetValue($outsideID)) {
            $loweringEnabled = false;
        }

        $msg = '';
        if ($loweringEnabled) {
            if ($closureState != $oldClosureState || ($oldTriggerTime == 0 && $closureState != self::CLOSURE_CLOSE)) {
                $oldS = $this->VMG_GetValueFormattedByIdent('ClosureState');
                $this->SetValue('ClosureState', $closureState);
                $this->SetValue('TriggerTime', $closureState == self::CLOSURE_CLOSE ? 0 : time());
                $conditionS .= ': state=' . $this->VMG_GetValueFormattedByIdent('ClosureState') . ' (old=' . $oldS . ')';

                if ($closureState != self::CLOSURE_CLOSE) {
                    if ($this->IsVentilationPhase($jstate)) {
                        // Wechsel offen <-> gekippt während laufender Lüftung: Phase fortsetzen
                        $msg = $conditionS . ', ventilation phase continues';
                    } else {
                        $delay = $this->GetDelaySeconds();
                        if ($delay > 0) {
                            $msg = $conditionS . ', started with delay of ' . $delay . 's';
                            $jstate['step'] = 'delay';
                            $jstate['duration'] = 0;
                            $this->SetCheckTimer($delay, $jstate);
                        } else {
                            $duration = $this->CalcDuration();
                            $msg = $conditionS . ', started ventilation phase' . ($duration > 0 ? ' of ' . $duration . 's' : ' with no duration');
                            $jstate['duration'] = $duration;
                            $this->AdjustTemperature(true, $jstate);
                            $this->SetCheckTimer($duration, $jstate);
                            $this->MonitorTemperature(true);
                        }
                        $this->WriteAttributeString('state', json_encode($jstate));
                    }
                } else {
                    if (($jstate['step'] ?? 'inactive') != 'inactive') {
                        $msg = $conditionS . ' => stop ventilation phase';
                        $jstate['duration'] = 0;
                        $this->MonitorTemperature(false);
                        $this->AdjustTemperature(false, $jstate);
                        $this->SetCheckTimer(0, $jstate);
                        $this->WriteAttributeString('state', json_encode($jstate));
                    } else {
                        $msg = $conditionS . ' => no timer';
                        $this->VMG_MaintainTimer('CheckTimer', 0);
                    }
                }
            } elseif ($closureState != self::CLOSURE_CLOSE && ($jstate['step'] ?? '') != 'delay') {
                $this->HandleSetpointChange($jstate);
            }
        } else {
            $this->SetValue('ClosureState', $closureState);
            if ($oldTriggerTime) {
                $msg = $conditionS . ', monitoring disabled => stop ventilation phase';
                $this->SetValue('TriggerTime', 0);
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
                $this->VMG_AddModuleActivity('changed set temperature of ' . implode(',', $changed) . ' => keep lowering, adjust saved values');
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
                $this->VMG_AddModuleActivity('changed set temperature of ' . implode(',', $changed) . ' => stop lowering');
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
        $closureState = $this->GetValue('ClosureState');
        $msg = 'state=' . $this->VMG_GetValueFormattedByIdent('ClosureState');

        if ($closureState != self::CLOSURE_CLOSE) {
            $step = $jstate['step'] ?? '';
            if ($step == '' || $step == 'delay' || $step == 'inactive') {
                if ($step == 'delay') {
                    $delay = $this->GetDelaySeconds();
                    if ($duration > $delay) {
                        $duration -= $delay;
                    }
                }
                $msg .= ', started ventilation phase' . ($duration > 0 ? ' of ' . $duration . 's' : ' with no duration');
                $this->AdjustTemperature(true, $jstate);
                $jstate['duration'] = $duration;
                $this->SetCheckTimer($duration, $jstate);
                $this->WriteAttributeString('state', json_encode($jstate));
                $this->MonitorTemperature(true);

                if ($this->ReadPropertyBoolean('with_reduce_humidity') && $this->GetValue('ReduceHumidityPossible') == false) {
                    $notifications[] = $this->BuildNotification('ReduceHumidityImpossible');
                }
            } elseif ($duration > 0) {
                $suspended = $this->ReadPropertyBoolean('notification_control') ? (bool) $this->GetValue('SuspendNotification') : false;
                if ($suspended) {
                    $msg .= ', notification suspended';
                } else {
                    $msg .= ', make notification';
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
                            $msg .= ', repeat notification after ' . $sec . 's';
                        }
                    }
                }
                $jstate['duration'] = 0;
                $this->SetCheckTimer($sec, $jstate);
                $this->WriteAttributeString('state', json_encode($jstate));
            } else {
                $msg .= ', no duration defined';
                $this->SetCheckTimer(0, $jstate);
                $this->WriteAttributeString('state', json_encode($jstate));
            }
        } else {
            if (($jstate['step'] ?? 'inactive') != 'inactive') {
                $msg .= ' => stop ventilation phase';
                $this->MonitorTemperature(false);
                $this->AdjustTemperature(false, $jstate);
                $jstate['duration'] = 0;
                $this->SetCheckTimer(0, $jstate);
                $this->WriteAttributeString('state', json_encode($jstate));
            } else {
                $msg .= ' => clear timer';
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
            $triggerTime = (int) $this->GetValue('TriggerTime');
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
        if (@$this->GetIDForIdent('RiskOfMold')) {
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
    }

    private function CalcByTimeunit(int $unit, int $val): int
    {
        $mul = [self::TIMEUNIT_SECONDS => 1, self::TIMEUNIT_MINUTES => 60, self::TIMEUNIT_HOURS => 3600, self::TIMEUNIT_DAYS => 86400];
        return $val * ($mul[$unit] ?? 0);
    }

    private function CalcDuration(): int
    {
        $state = $this->GetValue('ClosureState') == self::CLOSURE_TILT ? 'tilt' : 'open';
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
            return false;
        }
        if (function_exists('ECHOREMOTE_TextToSpeech') == false) {
            $this->SendDebug(__FUNCTION__, 'module "Echo Remote" not installed', 0);
            $this->VMG_AddModuleActivity('announcement not possible: module "Echo Remote" is not installed');
            return false;
        }
        $ok = false;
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
        }
        $this->VMG_AddModuleActivity('announcement: ' . $text . ($ok ? '' : ' (failed)'));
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
            'indoor_temp_varID'  => [-5, 45, 'Indoor temperature'],
            'indoor_hum_varID'   => [1, 100, 'Indoor humidity'],
            'outside_temp_varID' => [-45, 50, 'Outside temperature'],
            'outside_hum_varID'  => [1, 100, 'Outside humidity'],
            'air_pressure_varID' => [700, 1100, 'Air pressure'],
            'wall_temp_varID'    => [-30, 45, 'Wall surface temperature (sensor)'],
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
                $problems[] = $this->Translate($caption) . ': ' . $this->VMG_TranslateFormat('implausible value {value}', ['{value}' => (string) round($val, 2)]);
                continue;
            }
            if ($timeout > 0) {
                $updated = (int) (IPS_GetVariable($id)['VariableUpdated'] ?? 0);
                if ($updated > 0 && time() - $updated > $timeout) {
                    $status = max($status, self::SENSOR_STALE);
                    $problems[] = $this->Translate($caption) . ': ' . $this->VMG_TranslateFormat('no update since {time}', ['{time}' => date('d.m.Y H:i', $updated)]);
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
        if ($ti !== null && $te !== null && @$this->GetIDForIdent('ClosureState')) {
            $closure = (int) $this->GetValue('ClosureState');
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
        $closure = (int) $this->GetValue('ClosureState');
        $triggerTime = @$this->GetIDForIdent('TriggerTime') ? (int) $this->GetValue('TriggerTime') : 0;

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
                    $this->VMG_AddModuleActivity(sprintf('humidity peak ended (%.2f %%)', $phiNow));
                }
            } elseif ($phiNow - $minRh >= $this->ReadPropertyFloat('peak_rise')) {
                $c['peak'] = ['since' => $now, 'base' => $minRh];
                $this->VMG_AddModuleActivity(sprintf('humidity peak detected (%.2f %% -> %.2f %%)', $minRh, $phiNow));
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
        $suspended = $this->ReadPropertyBoolean('notification_control') ? (bool) $this->GetValue('SuspendNotification') : false;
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
        if ($sensorStatus != self::SENSOR_OK && (int) ($c['sensorStatus'] ?? self::SENSOR_OK) == self::SENSOR_OK) {
            $this->VMG_AddModuleActivity('sensor problem: ' . ($v['SensorProblems'] ?? ''));
            if ($suspended == false) {
                $notifications[] = 'SensorFault';
            }
        }
        $c['sensorStatus'] = $sensorStatus;
        if ($risk !== null && $risk != (int) ($c['risk'] ?? -1)) {
            $this->VMG_AddModuleActivity('risk of mold changed to ' . $risk . sprintf(' (surface humidity %.2f %%)', $v['WallSurfaceHumidity'] ?? 0));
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
            $this->VMG_SetValueIfChanged('LongTermMoldWarning', $longTerm);
        }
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
                $this->VMG_SetValueIfChanged('VentilationAdvice', $advice);
                $this->HandleAnnouncements($advice, $v, $closure, $triggerTime, $suspended);
            }
        }

        foreach ($notifications as $reason) {
            $this->VMG_AddModuleActivity('notification ' . $reason);
            $this->RunNotification($this->BuildNotification($reason));
        }
    }
}
