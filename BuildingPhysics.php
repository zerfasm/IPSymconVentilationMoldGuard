<?php

declare(strict_types=1);

/**
 * Bauphysikalische Berechnungen für Feuchte- und Schimmelschutz.
 *
 * Alle Funktionen sind zustandslos (static) und ohne IP-Symcon testbar.
 *
 * Grundlagen:
 *   - Sättigungsdampfdruck nach Magnus (Koeffizienten Sonntag 1990, wie DWD):
 *       über Wasser (t >= 0 °C): E = 6.112 * exp(17.62 * t / (243.12 + t))   [hPa]
 *       über Eis    (t <  0 °C): E = 6.112 * exp(22.46 * t / (272.62 + t))   [hPa]
 *   - Absolute Feuchte:  rho_w = 216.68 * e / T                               [g/m³]
 *   - Spezifische Feuchte: q = 622 * e / (p - 0.378 * e)                      [g/kg]
 *   - Temperaturfaktor DIN 4108-2 / DIN EN ISO 13788:
 *       fRsi = (theta_si - theta_e) / (theta_i - theta_e) = 1 - Rsi / RT = 1 - Rsi * U
 *   - TFxx: Oberflächentemperatur, bei der die Luft an der Oberfläche xx % relative Feuchte erreicht
 *       (TF100 = Taupunkt, TF80 = Grenze für Schimmelwachstum nach DIN 4108-2)
 */
class VMGBuildingPhysics
{
    public const MAGNUS_E0 = 6.112;

    public const WATER_A = 17.62;
    public const WATER_B = 243.12;

    public const ICE_A = 22.46;
    public const ICE_B = 272.62;

    public const KELVIN = 273.15;

    /** volumenbezogene Wärmekapazität von Luft rho * cp in Wh/(m³·K) */
    public const AIR_HEAT_CAPACITY = 0.34;

    /** Normluftdruck auf Meereshöhe in hPa */
    public const STANDARD_PRESSURE = 1013.25;

    /** Sättigungsdampfdruck in hPa */
    public static function SaturationVaporPressure(float $temp): float
    {
        if ($temp >= 0) {
            return self::MAGNUS_E0 * exp(self::WATER_A * $temp / (self::WATER_B + $temp));
        }
        return self::MAGNUS_E0 * exp(self::ICE_A * $temp / (self::ICE_B + $temp));
    }

    /** Dampfdruck in hPa aus Temperatur und relativer Feuchte (%) */
    public static function VaporPressure(float $temp, float $humidity): float
    {
        return $humidity / 100.0 * self::SaturationVaporPressure($temp);
    }

    /**
     * Temperatur, bei der der Sättigungsdampfdruck gleich $vaporPressure ist (Umkehrung der Magnus-Formel).
     * Ergebnis >= 0 °C: Wasser-Koeffizienten, sonst Eis-Koeffizienten (Reif-/Frostpunkt).
     */
    public static function TemperatureForSaturation(float $vaporPressure): ?float
    {
        if ($vaporPressure <= 0) {
            return null;
        }
        $ln = log($vaporPressure / self::MAGNUS_E0);
        $t = self::WATER_B * $ln / (self::WATER_A - $ln);
        if ($t < 0) {
            $t = self::ICE_B * $ln / (self::ICE_A - $ln);
        }
        return $t;
    }

    /** Taupunkt in °C */
    public static function DewPoint(float $temp, float $humidity): ?float
    {
        if ($humidity <= 0) {
            return null;
        }
        return self::TemperatureForSaturation(self::VaporPressure($temp, $humidity));
    }

    /** absolute Feuchte in g/m³ */
    public static function AbsoluteHumidity(float $temp, float $humidity): float
    {
        $e = self::VaporPressure($temp, $humidity);
        return 216.68 * $e / ($temp + self::KELVIN);
    }

    /** spezifische Feuchte in g/kg feuchter Luft; $pressure in hPa */
    public static function SpecificHumidity(float $temp, float $humidity, float $pressure): ?float
    {
        $e = self::VaporPressure($temp, $humidity);
        $d = $pressure - 0.378 * $e;
        if ($d <= 0) {
            return null;
        }
        return 622.0 * $e / $d;
    }

    /** Luftdruck in hPa aus Höhe über NN (internationale Standardatmosphäre) */
    public static function PressureFromAltitude(float $altitude): float
    {
        return self::STANDARD_PRESSURE * pow(1 - 0.0065 * $altitude / 288.15, 5.255);
    }

    /**
     * TFxx: Oberflächentemperatur, bei der die Raumluft (temp/humidity) an der Oberfläche
     * die relative Feuchte $surfaceHumidity (%) erreicht.
     */
    public static function SurfaceTemperatureForHumidity(float $temp, float $humidity, float $surfaceHumidity): ?float
    {
        if ($humidity <= 0 || $surfaceHumidity <= 0) {
            return null;
        }
        $e = self::VaporPressure($temp, $humidity);
        return self::TemperatureForSaturation($e / ($surfaceHumidity / 100.0));
    }

    /** relative Feuchte (%) der Raumluft an einer Oberfläche mit der Temperatur $surfaceTemp, max. 100 % */
    public static function SurfaceHumidity(float $temp, float $humidity, float $surfaceTemp): float
    {
        $e = self::VaporPressure($temp, $humidity);
        $phi = 100.0 * $e / self::SaturationVaporPressure($surfaceTemp);
        return min($phi, 100.0);
    }

    /** Oberflächentemperatur innen aus Temperaturfaktor */
    public static function SurfaceTemperature(float $indoorTemp, float $outsideTemp, float $fRsi): float
    {
        return $outsideTemp + $fRsi * ($indoorTemp - $outsideTemp);
    }

    /** Temperaturfaktor aus gemessener Oberflächentemperatur; null bei zu kleiner Temperaturdifferenz */
    public static function TemperatureFactor(float $indoorTemp, float $outsideTemp, float $surfaceTemp, float $minDelta = 5.0): ?float
    {
        $delta = $indoorTemp - $outsideTemp;
        if (abs($delta) < $minDelta) {
            return null;
        }
        return ($surfaceTemp - $outsideTemp) / $delta;
    }

    /** Normwerte der Wärmeübergangswiderstände für die U-Wert-Berechnung (DIN EN ISO 6946) */
    public const RSI_STANDARD = 0.13;
    public const RSE_STANDARD = 0.04;

    /** Wärmedurchlasswiderstand der Wandschichten R (ohne Übergangswiderstände) aus dem U-Wert */
    public static function LayerResistanceFromU(float $u): ?float
    {
        if ($u <= 0) {
            return null;
        }
        return 1.0 / $u - self::RSI_STANDARD - self::RSE_STANDARD;
    }

    /** Wärmedurchlasswiderstand der Wandschichten R aus RT (RT inkl. Rsi = 0,13 und Rse = 0,04) */
    public static function LayerResistanceFromRT(float $rt): ?float
    {
        if ($rt <= 0) {
            return null;
        }
        return $rt - self::RSI_STANDARD - self::RSE_STANDARD;
    }

    /**
     * Temperaturfaktor für die Bemessungssituation: fRsi = 1 - Rsi / (Rsi + R + Rse).
     * Ein höheres Rsi (Ecke, Möbel vor der Wand) verringert die Oberflächentemperatur.
     */
    public static function TemperatureFactorFromLayers(float $layerResistance, float $rsi, float $rse = self::RSE_STANDARD): ?float
    {
        if ($layerResistance <= 0) {
            return null;
        }
        return 1.0 - $rsi / ($rsi + $layerResistance + $rse);
    }

    /** Temperaturfaktor aus U-Wert (W/m²K) und innerem Wärmeübergangswiderstand Rsi (m²K/W), vereinfachte Näherung */
    public static function TemperatureFactorFromU(float $u, float $rsi): float
    {
        return 1.0 - $rsi * $u;
    }

    /** Temperaturfaktor aus Wärmedurchgangswiderstand RT (inkl. Rsi und Rse, m²K/W) */
    public static function TemperatureFactorFromRT(float $rt, float $rsi): ?float
    {
        if ($rt <= 0) {
            return null;
        }
        return 1.0 - $rsi / $rt;
    }

    /**
     * maximal zulässige relative Raumluftfeuchte (%), bei der an der Oberfläche
     * (Temperatur $surfaceTemp) gerade $limit % relative Feuchte entsteht.
     */
    public static function MaxIndoorHumidity(float $indoorTemp, float $surfaceTemp, float $limit = 80.0): float
    {
        return $limit * self::SaturationVaporPressure($surfaceTemp) / self::SaturationVaporPressure($indoorTemp);
    }

    /** Lüftungswärmeverlust in W: 0.34 Wh/(m³K) * V * n * (theta_i - theta_e); nur Verluste (>= 0) */
    public static function VentilationHeatLoss(float $volume, float $airChangeRate, float $indoorTemp, float $outsideTemp): float
    {
        return self::AIR_HEAT_CAPACITY * $volume * $airChangeRate * max(0.0, $indoorTemp - $outsideTemp);
    }

    /**
     * Richtwert für die Dauer einer Stoßlüftung (min) in Abhängigkeit der Außentemperatur
     * (Richtwerte von Verbraucherzentrale/Umweltbundesamt, linear interpoliert).
     */
    public static function RecommendedVentilationDuration(float $outsideTemp): float
    {
        $table = [
            [-10.0, 4.0],
            [0.0, 5.0],
            [5.0, 10.0],
            [10.0, 15.0],
            [15.0, 20.0],
            [20.0, 30.0],
        ];
        if ($outsideTemp <= $table[0][0]) {
            return $table[0][1];
        }
        $n = count($table);
        for ($i = 1; $i < $n; $i++) {
            if ($outsideTemp <= $table[$i][0]) {
                [$t0, $d0] = $table[$i - 1];
                [$t1, $d1] = $table[$i];
                return $d0 + ($d1 - $d0) * ($outsideTemp - $t0) / ($t1 - $t0);
            }
        }
        return $table[$n - 1][1];
    }
}
