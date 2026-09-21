<?php

namespace App\Services;

use App\Services\Exceptions\RegistryUnavailable;
use App\Support\RegistryCompany;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reads a company's published record from the Bulgarian commercial register.
 *
 * The register's portal exposes the deed behind the same JSON endpoint its
 * own search page uses. There is no key and no contract, so this class treats
 * the answer as untrusted: a missing field means the form is left for the
 * accountant to fill in, never an error.
 *
 * The response carries the current state of the deed as rendered HTML
 * fragments, one per numbered field of the register form:
 *
 *   1  identifier    3  legal form    5  seat and registered address
 *   2  company name  7  managers     10  board representatives
 *
 * Answers are cached for a day. Company details change a few times in a
 * company's life, and the register throttles hard enough to matter when an
 * accountant enters several companies in a row.
 */
class CommercialRegister
{
    private const FIELD_EIK = 'CR_F_1_L';

    private const FIELD_LEGAL_FORM = 'CR_F_3_L';

    private const FIELD_ADDRESS = 'CR_F_5_L';

    /** Managers first, board representatives second: both act as МОЛ. */
    private const FIELDS_REPRESENTATIVE = ['CR_F_7_L', 'CR_F_10_L'];

    /**
     * Labels the register appends to the address line. Everything from the
     * first one onwards is contact detail, not an address.
     */
    private const CONTACT_LABELS = [
        'Телефон:',
        'Факс:',
        'Адрес на електронна поща:',
        'Ел. поща:',
        'Интернет страница:',
    ];

    /**
     * @throws RegistryUnavailable when the register cannot be reached
     */
    public function lookup(string $eik): ?RegistryCompany
    {
        $eik = (string) preg_replace('/\D+/', '', $eik);

        if (! preg_match('/^\d{9}(\d{4})?$/', $eik)) {
            return null;
        }

        // Cache only the parsed 6-field DTO array (never the raw multi-KB deed
        // HTML), using `false` as a sentinel for "not found" so empty answers
        // stay cached while staying compatible with serializable_classes=false.
        /** @var array<string, string|null>|false $cached */
        $cached = Cache::remember(
            "registry:v2:{$eik}",
            now()->addDay(),
            function () use ($eik): array|false {
                $deed = $this->fetch($eik);

                if ($deed === null) {
                    return false;
                }

                return $this->toCompany($eik, $deed)?->toArray() ?? false;
            },
        );

        return is_array($cached) ? RegistryCompany::fromArray($cached) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetch(string $eik): ?array
    {
        $config = config('services.commercial_register');

        try {
            $response = Http::acceptJson()
                ->timeout((int) ($config['timeout'] ?? 8))
                ->get(rtrim((string) $config['url'], '/').'/'.$eik);
        } catch (ConnectionException $exception) {
            Log::warning('Commercial register unreachable', ['eik' => $eik, 'error' => $exception->getMessage()]);

            throw new RegistryUnavailable('The commercial register did not answer.', previous: $exception);
        }

        // The portal returns 429 under load and an empty 200 body for a deed
        // it does not hold, so the status alone does not tell the two apart.
        if ($response->status() === 429 || $response->serverError()) {
            throw new RegistryUnavailable("The commercial register answered {$response->status()}.");
        }

        $body = trim($response->body());

        if ($body === '' || ! $response->successful()) {
            return null;
        }

        $deed = $response->json();

        return is_array($deed) && $deed !== [] ? $deed : null;
    }

    /**
     * @param  array<string, mixed>  $deed
     */
    private function toCompany(string $eik, array $deed): ?RegistryCompany
    {
        $fields = $this->fields($deed);

        $name = $this->name($deed);

        // Without a name there is nothing worth filling in, and a deed that
        // answers with a different identifier is not the company we asked
        // for. The identifier field carries the old court case number after
        // it for companies registered before 2008.
        $identifier = trim(explode("\n", $fields[self::FIELD_EIK] ?? $eik)[0]);

        if ($name === null || $identifier !== $eik) {
            return null;
        }

        [$city, $address] = $this->seat($fields[self::FIELD_ADDRESS] ?? null);

        return new RegistryCompany(
            eik: $eik,
            name: $name,
            city: $city,
            address: $address,
            mol: $this->representative($fields),
            legalForm: ($fields[self::FIELD_LEGAL_FORM] ?? '') ?: null,
        );
    }

    /**
     * Flattens the deed into one plain-text value per register field.
     *
     * A deed is returned as sections of sub-deeds of groups of fields, and
     * only its current state, so the first entry for a field is the one in
     * force. Field codes repeat across sections for pledges and other
     * annexes; the first occurrence wins.
     *
     * @param  array<string, mixed>  $deed
     * @return array<string, string>
     */
    private function fields(array $deed): array
    {
        $fields = [];

        foreach ((array) ($deed['sections'] ?? []) as $section) {
            foreach ((array) (is_array($section) ? ($section['subDeeds'] ?? []) : []) as $subDeed) {
                foreach ((array) (is_array($subDeed) ? ($subDeed['groups'] ?? []) : []) as $group) {
                    foreach ((array) (is_array($group) ? ($group['fields'] ?? []) : []) as $field) {
                        if (! is_array($field) || ! is_string($field['nameCode'] ?? null)) {
                            continue;
                        }

                        $value = $this->text((string) ($field['htmlData'] ?? ''));

                        if ($value !== '' && ! isset($fields[$field['nameCode']])) {
                            $fields[$field['nameCode']] = $value;
                        }
                    }
                }
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $deed
     */
    private function name(array $deed): ?string
    {
        $name = trim((string) ($deed['fullName'] ?? $deed['companyName'] ?? ''));

        // The register wraps the name in quotes; the accounting software that
        // exports the reports writes it without them.
        $name = trim((string) preg_replace('/["„“”«»]/u', '', $name));

        return $name === '' ? null : mb_substr($name, 0, 255);
    }

    /**
     * Splits the seat field into a settlement and a street address.
     *
     * The register writes it as labelled lines — country, province, town with
     * its postcode, then district and street — and appends phone, e-mail and
     * website to the last line.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function seat(?string $seat): array
    {
        if ($seat === null || $seat === '') {
            return [null, null];
        }

        $city = null;
        $parts = [];

        foreach (explode("\n", $seat) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, 'Държава:') || str_starts_with($line, 'Област:')) {
                continue;
            }

            if (str_starts_with($line, 'Населено място:')) {
                $settlement = trim(explode(',', mb_substr($line, mb_strlen('Населено място:')))[0]);

                // "гр. София" is redundant in a field labelled town, while the
                // "с." of a village distinguishes it from the town of the
                // same name, so only the town prefix is dropped.
                $city = trim((string) preg_replace('/^гр\.\s*/u', '', $settlement)) ?: null;

                continue;
            }

            $line = $this->withoutContactDetails($line);

            // "бул./ул." is the register's label for the line, not part of
            // the address: the street type is repeated in the value itself.
            $line = trim((string) preg_replace('#^бул\./ул\.\s*#u', '', $line));

            if ($line !== '') {
                $parts[] = $line;
            }
        }

        $address = implode(', ', $parts);

        return [
            $city === null ? null : mb_substr($city, 0, 255),
            $address === '' ? null : mb_substr($address, 0, 255),
        ];
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function representative(array $fields): ?string
    {
        foreach (self::FIELDS_REPRESENTATIVE as $code) {
            $value = $fields[$code] ?? '';

            if ($value === '') {
                continue;
            }

            // One name per line when there are several, each followed by the
            // person's country. The first is enough for МОЛ.
            $name = trim(explode(', Държава:', explode("\n", $value)[0])[0]);

            if ($name !== '') {
                return mb_substr($name, 0, 255);
            }
        }

        return null;
    }

    /**
     * Turns one rendered field into plain text, keeping the line breaks that
     * separate an address line or a person from the next.
     */
    private function text(string $html): string
    {
        $text = (string) preg_replace('#<br\s*/?>#i', "\n", $html);
        $text = (string) preg_replace('#</(p|div|li|tr)>#i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $lines = array_filter(
            array_map(
                static fn (string $line): string => trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $line)),
                explode("\n", $text),
            ),
            static fn (string $line): bool => $line !== '',
        );

        return implode("\n", $lines);
    }

    private function withoutContactDetails(string $line): string
    {
        foreach (self::CONTACT_LABELS as $label) {
            $position = mb_strpos($line, $label);

            if ($position !== false) {
                $line = mb_substr($line, 0, $position);
            }
        }

        return trim($line);
    }
}
