<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Utils;

use Carbon\CarbonInterface;

/**
 * Jalali (Solar Hijri / Shamsi) calendar formatting, the official calendar in Iran.
 *
 * Used by MakesDates::translateDate() for the Persian (fa) locale so that
 * invoices, quotes, emails and the client portal show dates as 1405/09/10
 * instead of 2026-12-01.
 */
class JalaliDate
{
    private const MONTHS = [
        'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
        'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند',
    ];

    /** Indexed by Carbon's dayOfWeek: 0 = Sunday ... 6 = Saturday */
    private const DAYS = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'];

    public static function appliesTo(?string $locale): bool
    {
        return is_string($locale) && strncasecmp($locale, 'fa', 2) === 0;
    }

    /**
     * Converts a Gregorian date to Jalali using the 33-year arithmetic algorithm.
     *
     * @return array{0:int, 1:int, 2:int} [year, month, day]
     */
    public static function fromGregorian(int $gy, int $gm, int $gd): array
    {
        $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
        $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) + $gd + $g_d_m[$gm - 1];

        $jy = -1595 + (33 * intdiv($days, 12053));
        $days %= 12053;
        $jy += 4 * intdiv($days, 1461);
        $days %= 1461;

        if ($days > 365) {
            $jy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }

        if ($days < 186) {
            $jm = 1 + intdiv($days, 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + intdiv($days - 186, 30);
            $jd = 1 + (($days - 186) % 30);
        }

        return [$jy, $jm, $jd];
    }

    /**
     * Formats a date with a PHP date() style format string in the Jalali calendar.
     *
     * Date tokens Y y m n d j F M l D are converted; "-" separators become "/"
     * as is customary for Persian dates; backslash escapes are honoured; every
     * other token (time, timezone, ...) is delegated to Carbon unchanged.
     */
    public static function format(CarbonInterface $date, string $format): string
    {
        [$jy, $jm, $jd] = self::fromGregorian((int) $date->year, (int) $date->month, (int) $date->day);

        $out = '';
        $len = strlen($format);

        for ($i = 0; $i < $len; $i++) {
            $ch = $format[$i];

            switch ($ch) {
                case '\\':
                    $i++;
                    if ($i < $len) {
                        $out .= $format[$i];
                    }
                    break;
                case 'Y':
                    $out .= $jy;
                    break;
                case 'y':
                    $out .= substr((string) $jy, -2);
                    break;
                case 'm':
                    $out .= sprintf('%02d', $jm);
                    break;
                case 'n':
                    $out .= $jm;
                    break;
                case 'd':
                    $out .= sprintf('%02d', $jd);
                    break;
                case 'j':
                    $out .= $jd;
                    break;
                case '-':
                    $out .= '/';
                    break;
                case 'F':
                case 'M':
                    $out .= self::MONTHS[$jm - 1];
                    break;
                case 'l':
                case 'D':
                    $out .= self::DAYS[(int) $date->dayOfWeek];
                    break;
                default:
                    $out .= ctype_alpha($ch) ? $date->translatedFormat($ch) : $ch;
            }
        }

        return $out;
    }
}
