<?php

declare(strict_types=1);

/**
 * Lüftung & Schimmelschutz – Übersicht aller Räume
 *
 * Liest die Werte aller Instanzen "Lüftung & Schimmelschutz" und zeigt sie als Tabelle (HTML-Box):
 * eine Zeile je Raum mit Raumtemperatur, Raumfeuchte, Wandtemperatur, TF70, TF80, Schimmelrisiko,
 * Lüftungsempfehlung, Lüftungen heute und Lüftungsdauer heute. Optional ein Tagesprotokoll je Raum.
 * Die Raum-Instanzen werden dabei nicht verändert.
 */
class VentilationMoldOverview extends IPSModule
{
    private const ROOM_MODULE_GUID = '{22E6B5EE-DC4D-422E-A292-6EC2AD9FAD5C}';

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyBoolean('auto_rooms', true);
        $this->RegisterPropertyString('rooms', json_encode([]));
        $this->RegisterPropertyBoolean('sort_by_risk', true);
        $this->RegisterPropertyInteger('layout', 0); // 0 = kompakt (je Raum zwei Zeilen, passt in schmale Kacheln), 1 = Tabelle
        $this->RegisterPropertyInteger('update_interval', 1);
        $this->RegisterPropertyBoolean('with_daily_log', false);
        $this->RegisterPropertyInteger('daily_days', 30);

        $this->RegisterAttributeString('daily', json_encode([]));
        $this->RegisterAttributeString('maxrisk', json_encode([]));

        $this->RegisterTimer('Update', 0, 'IPS_RequestAction(' . $this->InstanceID . ', "Update", "");');
        $this->RegisterTimer('Daily', 0, 'IPS_RequestAction(' . $this->InstanceID . ', "Daily", "");');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->MaintainVariable('Overview', 'Übersicht', VARIABLETYPE_STRING, '~HTMLBox', 1, true);
        $this->MaintainVariable('DailyLog', 'Tagesprotokoll', VARIABLETYPE_STRING, '~HTMLBox', 2, $this->ReadPropertyBoolean('with_daily_log'));

        // Räume als Referenz eintragen (Anzeige "wird verwendet von" in Symcon)
        foreach ($this->GetReferenceList() as $ref) {
            $this->UnregisterReference($ref);
        }
        foreach ($this->GetRoomInstances() as $id) {
            $this->RegisterReference($id);
        }

        $this->SetTimerInterval('Update', max(1, $this->ReadPropertyInteger('update_interval')) * 60 * 1000);
        $this->SetTimerInterval('Daily', $this->ReadPropertyBoolean('with_daily_log') ? $this->MsecUntilDailyRun() : 0);
        $this->SetStatus(IS_ACTIVE);

        $this->UpdateOverview();
        if ($this->ReadPropertyBoolean('with_daily_log')) {
            $this->RenderDailyLog();
        }
    }

    public function RequestAction($ident, $value)
    {
        switch ($ident) {
            case 'Update':
                $this->UpdateOverview();
                return;
            case 'Daily':
                $this->WriteDailyLog();
                $this->SetTimerInterval('Daily', $this->MsecUntilDailyRun());
                return;
            case 'ClearDailyLog':
                $this->WriteAttributeString('daily', json_encode([]));
                $this->RenderDailyLog();
                return;
        }
        $this->SendDebug(__FUNCTION__, 'unbekannter Ident ' . $ident, 0);
    }

    // ------------------------------------------------------------------------------------------------------------

    /** Raum-Instanzen: alle des Moduls "Lüftung & Schimmelschutz" oder die ausgewählten */
    private function GetRoomInstances(): array
    {
        $ids = [];
        if ($this->ReadPropertyBoolean('auto_rooms')) {
            $ids = IPS_GetInstanceListByModuleID(self::ROOM_MODULE_GUID);
        } else {
            $list = json_decode($this->ReadPropertyString('rooms'), true);
            foreach (is_array($list) ? $list : [] as $row) {
                $ids[] = (int) ($row['instanceID'] ?? 0);
            }
        }
        $r = [];
        foreach ($ids as $id) {
            if ($id >= 10000 && IPS_InstanceExists($id) && IPS_GetInstance($id)['ModuleInfo']['ModuleID'] == self::ROOM_MODULE_GUID) {
                $r[] = (int) $id;
            }
        }
        return array_values(array_unique($r));
    }

    /** Variable einer Raum-Instanz suchen: direkt darunter oder in einer ihrer Dummy-Instanzen */
    private function FindVar(int $inst, string $ident): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $inst);
        if ($id !== false && $id > 0 && IPS_VariableExists($id)) {
            return (int) $id;
        }
        foreach (IPS_GetChildrenIDs($inst) as $child) {
            if (IPS_InstanceExists($child)) {
                $id = @IPS_GetObjectIDByIdent($ident, $child);
                if ($id !== false && $id > 0 && IPS_VariableExists($id)) {
                    return (int) $id;
                }
            }
        }
        return 0;
    }

    private function VarValue(int $inst, string $ident)
    {
        $id = $this->FindVar($inst, $ident);
        return $id > 0 ? GetValue($id) : null;
    }

    private function VarText(int $inst, string $ident): ?string
    {
        $id = $this->FindVar($inst, $ident);
        return $id > 0 ? (string) GetValueFormatted($id) : null;
    }

    /** Wert eines Sensors der Raum-Instanz (Eigenschaft mit Variablen-ID) */
    private function SensorValue(int $inst, string $prop): ?float
    {
        $id = (int) @IPS_GetProperty($inst, $prop);
        return ($id >= 10000 && IPS_VariableExists($id)) ? (float) GetValue($id) : null;
    }

    /** Anzeigename: "Raumname für Ansagen" der Raum-Instanz, sonst ihr Instanzname */
    private function RoomName(int $inst): string
    {
        $room = trim((string) @IPS_GetProperty($inst, 'tts_room'));
        return $room != '' ? $room : IPS_GetName($inst);
    }

    private function Num(?float $v, int $digits, string $unit): string
    {
        return $v === null ? '–' : number_format($v, $digits, ',', '.') . $unit;
    }

    private function Badge(?string $text, string $color): string
    {
        if ($text === null) {
            return '–';
        }
        return '<span style="display:inline-block;padding:1px 8px;border-radius:10px;font-size:0.85em;font-weight:600;color:#fff;background:' . $color . '">'
            . htmlspecialchars($text) . '</span>';
    }

    private function RiskColor(?int $risk): string
    {
        $map = [0 => '#16a34a', 1 => '#84cc16', 2 => '#eab308', 3 => '#ea580c', 4 => '#dc2626'];
        return $map[$risk] ?? '#9ca3af';
    }

    private function AdviceColor(?int $advice): string
    {
        // 0 nicht nötig, 1 empfohlen, 2 dringend, 3 nicht sinnvoll, 4 Fensterlüftung läuft, 5 Fenster schließen
        $map = [0 => '#16a34a', 1 => '#eab308', 2 => '#dc2626', 3 => '#9ca3af', 4 => '#2563eb', 5 => '#ea580c'];
        return $map[$advice] ?? '#9ca3af';
    }

    private function StatusColor(?int $status): string
    {
        // 0 nicht nötig, 1 noch offen, 2 ausreichend gelüftet
        $map = [0 => '#9ca3af', 1 => '#dc2626', 2 => '#16a34a'];
        return $map[$status] ?? '#9ca3af';
    }

    /** Alle Werte eines Raums */
    private function RoomData(int $inst): array
    {
        $risk = $this->VarValue($inst, 'RiskOfMold');
        $advice = $this->VarValue($inst, 'VentilationAdvice');
        $count = $this->VarValue($inst, 'VentilationsToday');
        $minutes = $this->VarValue($inst, 'VentilationDurationToday');
        $status = $this->VarValue($inst, 'VentilationStatusToday');
        $crit = $this->VarValue($inst, 'CriticalHours24h');
        $wall = $this->VarValue($inst, 'WallTemperature');
        $tf70 = $this->VarValue($inst, 'TF70');
        $tf80 = $this->VarValue($inst, 'TF80');
        return [
            'id'         => $inst,
            'name'       => $this->RoomName($inst),
            'active'     => IPS_GetInstance($inst)['InstanceStatus'] == IS_ACTIVE,
            'ti'         => $this->SensorValue($inst, 'indoor_temp_varID'),
            'rh'         => $this->SensorValue($inst, 'indoor_hum_varID'),
            'wall'       => $wall === null ? null : (float) $wall,
            'tf70'       => $tf70 === null ? null : (float) $tf70,
            'tf80'       => $tf80 === null ? null : (float) $tf80,
            'risk'       => $risk === null ? null : (int) $risk,
            'riskText'   => $this->VarText($inst, 'RiskOfMold'),
            'advice'     => $advice === null ? null : (int) $advice,
            'adviceText' => $this->VarText($inst, 'VentilationAdvice'),
            'count'      => $count === null ? null : (int) $count,
            'minutes'    => $minutes === null ? null : (float) $minutes,
            'status'     => $status === null ? null : (int) $status,
            'statusText' => $this->VarText($inst, 'VentilationStatusToday'),
            'crit'       => $crit === null ? null : (float) $crit,
        ];
    }

    private function UpdateOverview()
    {
        $rooms = [];
        foreach ($this->GetRoomInstances() as $inst) {
            $rooms[] = $this->RoomData($inst);
        }

        // höchstes Schimmelrisiko des Tages je Raum merken (für das Tagesprotokoll)
        $mr = json_decode($this->ReadAttributeString('maxrisk'), true);
        $today = date('Ymd');
        if (!is_array($mr) || ($mr['day'] ?? '') != $today) {
            $mr = ['day' => $today, 'rooms' => []];
        }
        foreach ($rooms as $r) {
            if ($r['risk'] !== null && $r['risk'] > ($mr['rooms'][$r['id']] ?? -1)) {
                $mr['rooms'][$r['id']] = $r['risk'];
            }
        }
        $this->WriteAttributeString('maxrisk', json_encode($mr));

        if ($this->ReadPropertyBoolean('sort_by_risk')) {
            usort($rooms, function ($a, $b) {
                return [($b['risk'] ?? -1), $a['name']] <=> [($a['risk'] ?? -1), $b['name']];
            });
        } else {
            usort($rooms, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        }

        if ($rooms == []) {
            $html = '<div style="padding:6px 8px;opacity:0.6">Keine Instanz „Lüftung &amp; Schimmelschutz“ gefunden</div>';
        } elseif ($this->ReadPropertyInteger('layout') == 0) {
            $html = '';
            foreach ($rooms as $r) {
                $vent = $r['count'] === null ? '' : ' · Lüftungen ' . $r['count'] . ' × / ' . $this->Num($r['minutes'], 0, ' min');
                $html .= '<div style="padding:6px 8px;border-top:1px solid rgba(128,128,128,0.25)' . ($r['active'] ? '' : ';opacity:0.5') . '">'
                    . '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px">'
                    . '<span style="font-weight:600;margin-right:auto">' . htmlspecialchars($r['name']) . ($r['active'] ? '' : ' (inaktiv)') . '</span>'
                    . ($r['riskText'] === null ? '' : $this->Badge('Schimmel: ' . $r['riskText'], $this->RiskColor($r['risk'])))
                    . ($r['adviceText'] === null ? '' : $this->Badge($r['adviceText'], $this->AdviceColor($r['advice'])))
                    . '</div><div style="font-size:0.85em;opacity:0.8;margin-top:2px">'
                    . $this->Num($r['ti'], 1, ' °C') . ' · ' . $this->Num($r['rh'], 0, ' %')
                    . ($r['wall'] === null ? '' : ' · Wand ' . $this->Num($r['wall'], 1, ' °C') . ' · TF70 ' . $this->Num($r['tf70'], 1, ' °C') . ' · TF80 ' . $this->Num($r['tf80'], 1, ' °C'))
                    . $vent . '</div></div>';
            }
            $html .= '<div style="padding:4px 8px;font-size:0.8em;opacity:0.6">Stand ' . date('d.m.Y H:i') . '</div>';
        } else {
            $th = 'padding:5px 6px;text-align:right;vertical-align:bottom;opacity:0.75;font-weight:600';
            $td = 'padding:5px 6px;text-align:right;white-space:nowrap;border-top:1px solid rgba(128,128,128,0.25)';
            $html = '<div style="overflow-x:auto;width:100%"><table style="width:100%;border-collapse:collapse;font-size:0.85em"><tr>'
                . '<th style="' . $th . ';text-align:left">Raum</th><th style="' . $th . '">Raum-<br>temp.</th><th style="' . $th . '">Raum-<br>feuchte</th>'
                . '<th style="' . $th . '">Wand-<br>temp.</th><th style="' . $th . '">TF70</th><th style="' . $th . '">TF80</th>'
                . '<th style="' . $th . ';text-align:center">Schimmel-<br>risiko</th><th style="' . $th . ';text-align:center">Lüftungs-<br>empfehlung</th>'
                . '<th style="' . $th . '">Lüftungen<br>heute</th><th style="' . $th . '">Lüftungsdauer<br>heute</th></tr>';
            foreach ($rooms as $r) {
                $rowStyle = $r['active'] ? '' : ' style="opacity:0.5"';
                $html .= '<tr' . $rowStyle . '>'
                    . '<td style="' . $td . ';text-align:left;font-weight:600">' . htmlspecialchars($r['name']) . ($r['active'] ? '' : ' (inaktiv)') . '</td>'
                    . '<td style="' . $td . '">' . $this->Num($r['ti'], 1, ' °C') . '</td>'
                    . '<td style="' . $td . '">' . $this->Num($r['rh'], 0, ' %') . '</td>'
                    . '<td style="' . $td . '">' . $this->Num($r['wall'], 1, ' °C') . '</td>'
                    . '<td style="' . $td . '">' . $this->Num($r['tf70'], 1, ' °C') . '</td>'
                    . '<td style="' . $td . '">' . $this->Num($r['tf80'], 1, ' °C') . '</td>'
                    . '<td style="' . $td . ';text-align:center">' . $this->Badge($r['riskText'], $this->RiskColor($r['risk'])) . '</td>'
                    . '<td style="' . $td . ';text-align:center">' . $this->Badge($r['adviceText'], $this->AdviceColor($r['advice'])) . '</td>'
                    . '<td style="' . $td . '">' . ($r['count'] === null ? '–' : $r['count'] . ' ×') . '</td>'
                    . '<td style="' . $td . '">' . $this->Num($r['minutes'], 0, ' min') . '</td>'
                    . '</tr>';
            }
            $html .= '</table></div><div style="padding:4px 8px;font-size:0.8em;opacity:0.6">Stand ' . date('d.m.Y H:i') . '</div>';
        }
        $this->SetValueIfChanged('Overview', $html);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Tagesprotokoll: um 23:59 Uhr eine Zeile je Raum (vor dem Tagesreset der Räume um 0:00 Uhr)
    // ------------------------------------------------------------------------------------------------------------

    private function MsecUntilDailyRun(): int
    {
        $now = time();
        $run = mktime(23, 59, 30, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
        if ($run <= $now + 30) {
            $run = mktime(23, 59, 30, (int) date('n', $now), (int) date('j', $now) + 1, (int) date('Y', $now));
        }
        return ($run - $now) * 1000;
    }

    private function WriteDailyLog()
    {
        if ($this->ReadPropertyBoolean('with_daily_log') == false) {
            return;
        }
        $this->UpdateOverview(); // aktualisiert auch das höchste Risiko des Tages
        $mr = json_decode($this->ReadAttributeString('maxrisk'), true);
        $list = json_decode($this->ReadAttributeString('daily'), true);
        if (!is_array($list)) {
            $list = [];
        }
        $day = date('Ymd');
        $rows = [];
        foreach ($this->GetRoomInstances() as $inst) {
            $r = $this->RoomData($inst);
            $max = $mr['rooms'][$inst] ?? $r['risk'];
            $rows[] = [
                'day'        => $day,
                'name'       => $r['name'],
                'count'      => $r['count'],
                'minutes'    => $r['minutes'],
                'risk'       => $max,
                'riskText'   => $max === null ? null : ([0 => 'Keins', 1 => 'Gering', 2 => 'Erhöht', 3 => 'Hoch', 4 => 'Tauwasser'][$max] ?? (string) $max),
                'crit'       => $r['crit'],
                'status'     => $r['status'],
                'statusText' => $r['statusText'],
            ];
        }
        usort($rows, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        // gleichen Tag nicht doppelt eintragen
        $list = array_values(array_filter($list, fn ($e) => ($e['day'] ?? '') != $day));
        $list = array_merge($rows, $list);
        $keepFrom = date('Ymd', strtotime('-' . max(1, $this->ReadPropertyInteger('daily_days')) . ' days'));
        $list = array_values(array_filter($list, fn ($e) => ($e['day'] ?? '') > $keepFrom));
        $this->WriteAttributeString('daily', json_encode($list));
        $this->RenderDailyLog();
    }

    private function RenderDailyLog()
    {
        if (@$this->GetIDForIdent('DailyLog') == false) {
            return;
        }
        $list = json_decode($this->ReadAttributeString('daily'), true);
        if (!is_array($list) || $list == []) {
            $this->SetValueIfChanged('DailyLog', '<div style="padding:6px 8px;opacity:0.6">Noch keine Einträge (Eintrag täglich um 23:59 Uhr)</div>');
            return;
        }
        $th = 'padding:5px 6px;text-align:right;vertical-align:bottom;opacity:0.75;font-weight:600';
        $td = 'padding:5px 6px;text-align:right;white-space:nowrap;border-top:1px solid rgba(128,128,128,0.25)';
        $html = '<div style="overflow-x:auto;width:100%"><table style="width:100%;border-collapse:collapse;font-size:0.85em"><tr>'
            . '<th style="' . $th . ';text-align:left">Tag</th><th style="' . $th . ';text-align:left">Raum</th><th style="' . $th . '">Lüftungen</th>'
            . '<th style="' . $th . '">Dauer</th><th style="' . $th . ';text-align:center">höchstes Risiko</th><th style="' . $th . '">krit. Stunden</th>'
            . '<th style="' . $th . ';text-align:center">ausreichend gelüftet</th></tr>';
        foreach ($list as $e) {
            $d = DateTime::createFromFormat('Ymd', (string) $e['day']);
            $html .= '<tr><td style="' . $td . ';text-align:left">' . ($d ? $d->format('d.m.') : '') . '</td>'
                . '<td style="' . $td . ';text-align:left">' . htmlspecialchars((string) $e['name']) . '</td>'
                . '<td style="' . $td . '">' . ($e['count'] === null ? '–' : $e['count'] . ' ×') . '</td>'
                . '<td style="' . $td . '">' . $this->Num($e['minutes'] === null ? null : (float) $e['minutes'], 0, ' min') . '</td>'
                . '<td style="' . $td . ';text-align:center">' . $this->Badge($e['riskText'], $this->RiskColor($e['risk'])) . '</td>'
                . '<td style="' . $td . '">' . $this->Num($e['crit'] === null ? null : (float) $e['crit'], 1, ' h') . '</td>'
                . '<td style="' . $td . ';text-align:center">' . $this->Badge($e['statusText'], $this->StatusColor($e['status'])) . '</td></tr>';
        }
        $html .= '</table></div>';
        $this->SetValueIfChanged('DailyLog', $html);
    }

    private function SetValueIfChanged(string $ident, $value)
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id && GetValue($id) !== $value) {
            $this->SetValue($ident, $value);
        }
    }
}
