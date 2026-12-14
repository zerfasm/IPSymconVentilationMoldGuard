<?php

declare(strict_types=1);

/**
 * Allgemeine Hilfsfunktionen für IP-Symcon-Module.
 * Bewusst ohne externe Submodule, damit die Bibliothek eigenständig installierbar ist.
 */
trait VMGModuleHelper
{
    protected function VMG_MaintainTimer(string $name, int $msec)
    {
        $msec = max(0, $msec);
        if ($this->GetTimerInterval($name) != $msec) {
            $this->SetTimerInterval($name, $msec);
        }
    }

    protected function VMG_MaintainStatus(int $status)
    {
        if ($this->GetStatus() != $status) {
            $this->SetStatus($status);
        }
    }

    protected function VMG_MaintainAction(string $ident, bool $enable)
    {
        if (@$this->GetIDForIdent($ident) == false) {
            return;
        }
        if ($enable) {
            $this->EnableAction($ident);
        } else {
            $this->DisableAction($ident);
        }
    }

    protected function VMG_IsValidID($id): bool
    {
        return is_int($id) && $id >= 10000;
    }

    protected function VMG_VariableIsValid($id): bool
    {
        return $this->VMG_IsValidID($id) && IPS_VariableExists($id);
    }

    protected function VMG_UnregisterAllReferences()
    {
        foreach ($this->GetReferenceList() as $id) {
            $this->UnregisterReference($id);
        }
    }

    protected function VMG_UnregisterMessagesOfType(int $messageType)
    {
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                if ($message == $messageType) {
                    $this->UnregisterMessage($senderID, $message);
                }
            }
        }
    }

    protected function VMG_TranslateFormat(string $text, array $vars = []): string
    {
        return strtr($this->Translate($text), $vars);
    }

    protected function VMG_bool2str($b): string
    {
        return $b ? 'true' : 'false';
    }

    protected function VMG_seconds2duration(int $sec): string
    {
        $sec = max(0, $sec);
        $d = intdiv($sec, 86400);
        $h = intdiv($sec % 86400, 3600);
        $m = intdiv($sec % 3600, 60);
        $s = $sec % 60;
        $r = '';
        if ($d > 0) {
            $r .= $d . 'd ';
        }
        return $r . sprintf('%02d:%02d:%02d', $h, $m, $s);
    }

    protected function VMG_GetValueFormattedByIdent(string $ident): string
    {
        $id = $this->VarID($ident);
        return $id ? (string) GetValueFormatted($id) : '';
    }

    protected function VMG_SetValueIfChanged(string $ident, $value)
    {
        $id = $this->VarID($ident); // auch Variablen in Dummy-Instanzen
        if ($id == false) {
            return;
        }
        if (GetValue($id) !== $value) {
            $this->VarSet($ident, $value);
        }
    }

    protected function VMG_PopupMessage(string $msg)
    {
        $this->UpdateFormField('PopupText', 'caption', $msg);
        $this->UpdateFormField('Popup', 'visible', true);
    }

    protected function VMG_AddModuleActivity(string $msg, int $max = 30)
    {
        $list = @json_decode($this->ReadAttributeString('activity'), true);
        if (is_array($list) == false) {
            $list = [];
        }
        array_unshift($list, ['ts' => time(), 'msg' => $msg]);
        $list = array_slice($list, 0, $max);
        $this->WriteAttributeString('activity', json_encode($list));
    }

    /**
     * Variablenprofil anlegen bzw. auf den Sollzustand bringen.
     * Wird bei jedem ApplyChanges() aufgerufen, damit z. B. die Nachkommastellen immer stimmen.
     */
    protected function VMG_MaintainProfile(string $name, int $type, string $prefix, string $suffix, $min, $max, $step, int $digits, string $icon, array $associations = [])
    {
        if (IPS_VariableProfileExists($name)) {
            $profile = IPS_GetVariableProfile($name);
            if ($profile['ProfileType'] != $type) {
                IPS_DeleteVariableProfile($name);
            }
        }
        if (IPS_VariableProfileExists($name) == false) {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileText($name, $prefix, $suffix);
        if ($type != VARIABLETYPE_BOOLEAN) {
            IPS_SetVariableProfileValues($name, $min, $max, $step);
        }
        if ($type == VARIABLETYPE_FLOAT) {
            IPS_SetVariableProfileDigits($name, $digits);
        }
        IPS_SetVariableProfileIcon($name, $icon);
        if ($associations != []) {
            // Wert passend zum Profiltyp umwandeln (Symcon verlangt bool/int/float)
            $cast = function ($value) use ($type) {
                switch ($type) {
                    case VARIABLETYPE_BOOLEAN:
                        return (bool) $value;
                    case VARIABLETYPE_INTEGER:
                        return (int) $value;
                    default:
                        return (float) $value;
                }
            };
            $wanted = [];
            foreach ($associations as $a) {
                if (is_array($a) == false || array_key_exists('Value', $a) == false) {
                    continue;
                }
                $wanted[] = $a;
            }
            // nicht mehr benötigte Assoziationen entfernen (bei Boolean-Profilen lässt Symcon das nicht zu, dort werden beide Werte immer neu gesetzt)
            if ($type != VARIABLETYPE_BOOLEAN) {
                $profile = IPS_GetVariableProfile($name);
                foreach ($profile['Associations'] ?? [] as $old) {
                    if (array_key_exists('Value', $old) == false) {
                        continue;
                    }
                    $found = false;
                    foreach ($wanted as $a) {
                        if ($cast($a['Value']) == $old['Value']) {
                            $found = true;
                            break;
                        }
                    }
                    if ($found == false) {
                        @IPS_SetVariableProfileAssociation($name, $old['Value'], '', '', -1);
                    }
                }
            }
            foreach ($wanted as $a) {
                IPS_SetVariableProfileAssociation($name, $cast($a['Value']), $this->Translate((string) ($a['Name'] ?? '')), (string) ($a['Icon'] ?? ''), (int) ($a['Color'] ?? -1));
            }
        }
    }

    /** sucht in einem Formular-Baum ein Element anhand von "name" und wendet $fn darauf an */
    protected function VMG_PatchFormElement(array &$elements, string $name, callable $fn): bool
    {
        foreach ($elements as &$element) {
            if (isset($element['name']) && $element['name'] === $name) {
                $fn($element);
                return true;
            }
            foreach (['items', 'popup'] as $key) {
                if (isset($element[$key]) && is_array($element[$key])) {
                    $children = &$element[$key];
                    if ($key == 'popup') {
                        if (isset($children['items']) && $this->VMG_PatchFormElement($children['items'], $name, $fn)) {
                            return true;
                        }
                    } elseif ($this->VMG_PatchFormElement($children, $name, $fn)) {
                        return true;
                    }
                    unset($children);
                }
            }
        }
        return false;
    }
}
