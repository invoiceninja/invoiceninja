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

use App\Models\Client;
use App\Utils\Traits\MakesDates;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use stdClass;

//30-10-2023: due to HTML encoding, need to remove </ from string when searching for matches
class Helpers
{
    use MakesDates;

    private const RESERVED_KEYWORD_MAX_LENGTH = 16384;

    private const RESERVED_KEYWORD_MAX_MATCHES = 32;

    public static function sharedEmailVariables(?Client $client, ?array $settings = null): array
    {
        if (! $client) {
            $elements['signature'] = '';
            $elements['settings'] = new stdClass();
            $elements['whitelabel'] = true;
            $elements['company'] = '';

            return $elements;
        }

        $_settings = is_null($settings) ? $client->getMergedSettings() : $settings;

        $elements['signature'] = \App\Services\Pdf\Purify::cleanEmailHtml($_settings->email_signature);
        $elements['settings'] = $_settings;
        $elements['whitelabel'] = $client->company->account->isPaid() ? true : false;
        $elements['company'] = $client->company;

        return $elements;
    }

    /**
     * A centralised method to format the custom fields content.
     *
     * @param mixed|null $custom_fields
     * @param mixed $field
     * @param mixed $value
     * @param \App\Models\Client|null $entity
     *
     * @return null|string
     */
    public function formatCustomFieldValue($custom_fields, $field, $value, $entity = null): ?string
    {
        $custom_field = '';
        $quote_or_credit_field = false;

        if ($custom_fields && stripos($field, 'quote') !== false && property_exists($custom_fields, $field)) {
            $custom_field = $custom_fields->{$field};
            $custom_field_parts = explode('|', $custom_field);

            if (count($custom_field_parts) >= 2) {
                $custom_field = $custom_field_parts[1];
            }

            $quote_or_credit_field = true;

        } elseif ($custom_fields && stripos($field, 'credit') !== false && property_exists($custom_fields, $field)) {
            $custom_field = $custom_fields->{$field};
            $custom_field_parts = explode('|', $custom_field);

            if (count($custom_field_parts) >= 2) {
                $custom_field = $custom_field_parts[1];
            }

            $quote_or_credit_field = true;

        } elseif ($custom_fields && stripos($field, 'credit') !== false) {
            $field = str_replace("credit", "invoice", $field);
        } elseif ($custom_fields && stripos($field, 'quote') !== false) {
            $field = str_replace("quote", "invoice", $field);
        }

        if (!$quote_or_credit_field && $custom_fields && property_exists($custom_fields, $field)) {
            $custom_field = $custom_fields->{$field};
            $custom_field_parts = explode('|', $custom_field);

            if (count($custom_field_parts) >= 2) {
                $custom_field = $custom_field_parts[1];
            }
        }

        switch ($custom_field) {
            case 'date':
                return is_null($entity) ? $value : $this->translateDate($value, $entity->date_format(), $entity->locale());


            case 'switch':
                return trim($value ?? '') == 'yes' ? ctrans('texts.yes') : ctrans('texts.no');


            default:
                return is_null($value) ? '' : $this->processReservedKeywords($value, $entity);

        }
    }

    /**
     * A centralised method to make custom field.
     * @param mixed|null $custom_fields
     * @param mixed $field
     *
     * @return string
     */
    public function makeCustomField($custom_fields, $field): string
    {

        if ($custom_fields && property_exists($custom_fields, $field)) {
            $custom_field = $custom_fields->{$field};

            $custom_field_parts = explode('|', $custom_field);

            return $custom_field_parts[0];
        }

        $field = str_replace(["quote","credit"], ["invoice", "invoice"], $field);

        if ($custom_fields && property_exists($custom_fields, $field)) {
            $custom_field = $custom_fields->{$field};

            $custom_field_parts = explode('|', $custom_field);

            return $custom_field_parts[0];
        }

        return '';
    }

    /**
     * Process reserved keywords on PDF.
     *
     * @param string $value
     * @param \App\Models\Client|\App\Models\Company|\App\Models\Vendor $entity
     * @param null|Carbon $currentDateTime
     * @return null|string
     */
    public static function processReservedKeywords(?string $value, $entity, $currentDateTime = null): ?string
    {
        if (! $value) {
            return '';
        }

        // 04-10-2022 Return Early if no reserved keywords are present, this is a very expensive process
        $string_hit = false;

        foreach ([':MONTH',':YEAR',':QUARTER',':WEEK', 'MONTHYEAR' ] as $string) {
            if (stripos($value, $string) !== false) {
                $string_hit = true;
                break;
            }
        }

        if (!$string_hit) {
            return $value;
        }

        if (strlen($value) > self::RESERVED_KEYWORD_MAX_LENGTH) {
            return $value;
        }

        // 04-10-2022 Return Early if no reserved keywords are present, this is a very expensive process
        Carbon::setLocale($entity->locale());

        if (!$currentDateTime) {
            $currentDateTime = Carbon::now()->timezone($entity->timezone()->name);
        }

        $monthStart = $currentDateTime->copy()->startOfMonth();
        $rangeSeparator = '-';

        $replacements = [
            'literal' => [
                ':MONTH_BEFORE' => \sprintf(
                    '%s %s %s',
                    $currentDateTime->copy()->subMonth()->translatedFormat($entity->date_format()),
                    $rangeSeparator,
                    $currentDateTime->copy()->subDay()->translatedFormat($entity->date_format()),
                ),
                ':YEAR_BEFORE' => \sprintf(
                    '%s %s %s',
                    $currentDateTime->copy()->subYear()->translatedFormat($entity->date_format()),
                    $rangeSeparator,
                    $currentDateTime->copy()->subDay()->translatedFormat($entity->date_format()),
                ),
                ':MONTH_AFTER' => \sprintf(
                    '%s %s %s',
                    $currentDateTime->translatedFormat($entity->date_format()),
                    $rangeSeparator,
                    $currentDateTime->copy()->addMonth()->subDay()->translatedFormat($entity->date_format()),
                ),
                ':YEAR_AFTER' => \sprintf(
                    '%s %s %s',
                    $currentDateTime->translatedFormat($entity->date_format()),
                    $rangeSeparator,
                    $currentDateTime->copy()->addYear()->subDay()->translatedFormat($entity->date_format()),
                ),
                ':MONTHYEAR' => \sprintf(
                    '%s %s',
                    $monthStart->translatedFormat('F'),
                    $currentDateTime->year,
                ),
                ':MONTH' => $monthStart->translatedFormat('F'),
                ':YEAR' => $currentDateTime->year,
                ':QUARTER' => 'Q' . $currentDateTime->quarter,
                ':WEEK_BEFORE' => \sprintf(
                    '%s %s %s',
                    $currentDateTime->copy()->subDays(7)->translatedFormat($entity->date_format()),
                    $rangeSeparator,
                    $currentDateTime->copy()->subDays(1)->translatedFormat($entity->date_format())
                ),
                ':WEEK_AHEAD' => \sprintf(
                    '%s %s %s',
                    $currentDateTime->copy()->addDays(7)->translatedFormat($entity->date_format()),
                    $rangeSeparator,
                    $currentDateTime->copy()->addDays(13)->translatedFormat($entity->date_format())
                ),
                ':WEEK' => \sprintf(
                    '%s %s %s',
                    $currentDateTime->translatedFormat($entity->date_format()),
                    $rangeSeparator,
                    $currentDateTime->copy()->addDays(6)->translatedFormat($entity->date_format())
                ),
            ],
            'raw' => [
                ':MONTHYEAR' => $currentDateTime->month,
                ':MONTH' => $currentDateTime->month,
                ':YEAR' => $currentDateTime->year,
                ':QUARTER' => $currentDateTime->quarter,
            ],
            'ranges' => [
                'MONTHYEAR' => $monthStart,
            ],
            'ranges_raw' => [
                'MONTH' => $currentDateTime->month,
                'YEAR' => $currentDateTime->year,
            ],
        ];

        // First case, with ranges.
        preg_match_all('/\[(.*?)]/', $value, $ranges);

        $matches = array_slice(array_shift($ranges), 0, self::RESERVED_KEYWORD_MAX_MATCHES);

        foreach ($matches as $match) {
            if (! Str::contains($match, '|')) {
                continue;
            }

            $parts = explode('|', $match, 2); // [ '[MONTH', 'MONTH+2]' ]

            $left = substr($parts[0], 1); // 'MONTH'
            $right = substr($parts[1], 0, -1); // MONTH+2

            // If left side is not part of replacements, skip.
            if (! array_key_exists($left, $replacements['ranges'])) {
                continue;
            }

            $monthOffset = 0;

            if ($right !== 'MONTHYEAR') {
                if (preg_match('/^MONTHYEAR(?<operator>[+-])(?<months>\d+)$/', $right, $rangeCalculation) !== 1) {
                    continue;
                }

                $monthOffset = (int) $rangeCalculation['months'];

                if ($rangeCalculation['operator'] === '-') {
                    $monthOffset *= -1;
                }
            }

            $replacement = sprintf(
                '%s %s %s',
                $monthStart->translatedFormat('F Y'),
                $rangeSeparator,
                $monthStart->copy()->addMonths($monthOffset)->translatedFormat('F Y'),
            );

            $value = Str::replaceFirst($match, $replacement, $value);
        }

        // Second case with more common calculations.
        preg_match_all('/:([^:\s]+)/', $value, $common);

        $matches = array_slice(array_shift($common), 0, self::RESERVED_KEYWORD_MAX_MATCHES);

        foreach ($matches as $match) {
            $matches = collect($replacements['literal'])->filter(function ($value, $key) use ($match) {
                return Str::startsWith($match, $key);
            });

            if ($matches->count() === 0) {
                continue;
            }

            if (! Str::contains(str_replace("</", "", $match), ['-', '+', '/', '*'])) {
                $value = preg_replace(
                    sprintf('/%s/', $matches->keys()->first()),
                    $replacements['literal'][$matches->keys()->first()],
                    $value,
                    1
                );
            }

            if (Str::contains(str_replace("</", "", $match), ['-', '+', '/', '*'])) {
                if (preg_match('/(?!^-)[+*\/-](\s?-)?/', $match, $_matches) !== 1) {
                    continue;
                }

                $_operation = $_matches[0];

                $_value = explode($_operation, $match); // [:MONTH, 4]

                $raw = strtr($matches->keys()->first(), $replacements['raw']); // :MONTH => 1

                $number = preg_replace('/[^0-9]/', '', $_value[1]); // :MONTH+1. || :MONTH+2! => 1 || 2

                if ($number === '') { // :YEAR-:YEAR+1 => the operator is a separator, not a calculation
                    $value = preg_replace(
                        sprintf('/%s/', $matches->keys()->first()),
                        $replacements['literal'][$matches->keys()->first()],
                        $value,
                        1
                    );

                    continue;
                }

                $target = "/{$matches->keys()->first()}\\{$_operation}{$number}/"; // /:$KEYWORD\\$OPERATION$VALUE => /:MONTH\\+1

                $output = (int) $raw + (int) $_value[1];

                if ($_operation == '+') {
                    $output = (int) $raw + (int) $_value[1]; // 1 (:MONTH) + 4
                }

                if ($_operation == '-') {
                    $output = (int) $raw - (int) $_value[1]; // 1 (:MONTH) - 4
                }

                if ($_operation == '/' && (int) $_value[1] != 0) {
                    $output = (int) $raw / (int) $_value[1]; // 1 (:MONTH) / 4
                }

                if ($_operation == '*') {
                    $output = (int) $raw * (int) $_value[1]; // 1 (:MONTH) * 4
                }

                if ($matches->keys()->first() == ':MONTH') {
                    $output = \Carbon\Carbon::create()->month((int) $output)->translatedFormat('F');
                }

                if ($matches->keys()->first() == ':MONTHYEAR') {
                    $final_date = $monthStart->copy()->addMonths((int) $output - $currentDateTime->month);

                    $output = \sprintf(
                        '%s %s',
                        $final_date->translatedFormat('F'),
                        $final_date->year,
                    );
                }

                if ($matches->keys()->first() == ':QUARTER') {
                    // Use date math to properly handle quarter wrapping (Q4+1 = Q1 of next year)
                    if ($_operation == '+') {
                        $final_date = $currentDateTime->copy()->addQuarters((int) $_value[1]);
                    } elseif ($_operation == '-') {
                        $final_date = $currentDateTime->copy()->subQuarters((int) $_value[1]);
                    } else {
                        // For division/multiplication, calculate target quarter and use date math
                        // Calculate how many quarters to add/subtract from current quarter
                        $quarters_to_add = $output - $currentDateTime->quarter;
                        $final_date = $currentDateTime->copy();
                        if ($quarters_to_add != 0) {
                            $final_date = $quarters_to_add > 0
                                ? $final_date->addQuarters($quarters_to_add)
                                : $final_date->subQuarters(abs($quarters_to_add));
                        }
                    }
                    $output = 'Q' . $final_date->quarter;
                }

                $value = preg_replace(
                    $target,
                    $output,
                    $value,
                    1
                );
            }
        }

        return $value;
    }

    /**
     * Resolve the font from the supported fonts array.
     *
     * @param string $font
     * @return array
     */
    public static function resolveFont(string $font = 'Arial'): array
    {
        return $font
            ? ['name' => str_replace('_', ' ', $font), 'url' => sprintf('https://fonts.googleapis.com/css2?family=%s&display=swap', str_replace('_', '+', $font))]
            : ['name' => 'Arial', 'url' => ''];
    }

    /**
     * Ensure a value is an array. If it is a JsonResponse, decode and return its data.
     * Use when code may receive either an array or a JsonResponse (e.g. from a controller).
     *
     * @param mixed $value
     * @return array
     */
    public static function responseToArray(mixed $value): array
    {
        if ($value instanceof JsonResponse) {
            $decoded = $value->getData(true);

            return is_array($decoded) ? $decoded : [];
        }

        if (is_array($value)) {
            return $value;
        }

        return [];
    }
}
