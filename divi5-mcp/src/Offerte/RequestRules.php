<?php
namespace Divi5Mcp\Offerte;

use Divi5Mcp\Forms\EntryMask;

/**
 * Quote requests of Offerte Wizard (pure): counts for the summary, and one request in the shape of
 * get_offerte_requests with the customer's details masked. A request is the array OfferteWizard\SubmissionBuilder
 * builds and Storage keeps (version 1.10.1). The floor plan token and the stored mail text are never returned.
 */
final class RequestRules
{
    /** The plugin's statuses (Storage::STATUS_*), with what they mean. */
    const STATUSES = ['nieuw' => 'new: nothing was sent to the customer yet', 'verstuurd' => 'a quote was sent', 'afgehandeld' => 'handled by the owner without a quote mail'];
    /** How the visitor gave the sizes (m2_keuze). */
    const SIZE_CHOICES = ['ja' => 'typed the m2', 'nee' => 'does not know the m2', 'bouwplan' => 'uploaded a floor plan'];
    const MAX_PER_PAGE = 25;
    /** The summary reads at most this many requests, newest first. */
    const MAX_COUNTED = 5000;
    const PERSONAL_DATA_NOTE = 'These are quote requests: personal data of the people who asked for a quote. Use them only for what the user asked, do not copy them into pages, files, other tools or other conversations, and do not keep them longer than this task.';

    /**
     * @param array<int, array{status: string, time: int, data: array|null}> $rows
     * @return array<string, mixed>
     */
    public static function summary(array $rows, int $now): array
    {
        $out = [
            'counted' => count($rows),
            'per_status' => array_fill_keys(array_keys(self::STATUSES), 0),
            'last_7_days' => 0,
            'last_30_days' => 0,
            'per_size_choice' => array_fill_keys(array_keys(self::SIZE_CHOICES), 0),
            'with_price_indication' => 0,
            'with_floor_plan_file' => 0,
            'with_painting' => 0,
            'unreadable' => 0,
        ];
        foreach ($rows as $row) {
            $status = isset(self::STATUSES[$row['status']]) ? $row['status'] : 'nieuw';
            $out['per_status'][$status]++;
            $age = $now - (int) $row['time'];
            if ($age <= 7 * 86400) {
                $out['last_7_days']++;
            }
            if ($age <= 30 * 86400) {
                $out['last_30_days']++;
            }
            $data = $row['data'];
            if (!is_array($data)) {
                $out['unreadable']++;
                continue;
            }
            $choice = (string) ($data['m2_keuze'] ?? '');
            if (isset($out['per_size_choice'][$choice])) {
                $out['per_size_choice'][$choice]++;
            }
            if (!empty($data['pricing'])) {
                $out['with_price_indication']++;
            }
            if ((string) ($data['plan_token'] ?? '') !== '') {
                $out['with_floor_plan_file']++;
            }
            if (!empty($data['schilderen'])) {
                $out['with_painting']++;
            }
        }
        return $out;
    }

    /**
     * @param array $data the stored request
     * @param array{id: int, date: string, status: string, sent_at: int, quote: array|null} $meta
     * @return array<string, mixed>
     */
    public static function row(array $data, array $meta, bool $unmask): array
    {
        $text = static function ($value): string {
            return is_scalar($value) ? (string) $value : '';
        };
        $name = trim($text($data['first_name'] ?? '') . ' ' . $text($data['last_name'] ?? ''));
        $personal = static function (string $value, string $type) use ($unmask): string {
            return $unmask || $value === '' ? $value : (string) EntryMask::mask($value, $type);
        };
        $remarks = $text($data['beschrijving'] ?? '');
        $rooms = [];
        foreach (is_array($data['rooms'] ?? null) ? $data['rooms'] : [] as $room) {
            if (is_array($room)) {
                $rooms[] = ['name' => $text($room['name'] ?? ''), 'floor_m2' => $room['floor_m2'] ?? null, 'wall_m2' => $room['wall_m2'] ?? null];
            }
        }
        $quote = is_array($meta['quote']) ? $meta['quote'] : null;
        if ($quote !== null && !$unmask && isset($quote['note'])) {
            $quote['note'] = (string) EntryMask::scrub($text($quote['note']));
        }
        return [
            'id' => (int) $meta['id'],
            'date' => (string) $meta['date'],
            'status' => isset(self::STATUSES[$meta['status']]) ? $meta['status'] : 'nieuw',
            'quote_sent_at' => (int) $meta['sent_at'] > 0 ? gmdate('Y-m-d H:i', (int) $meta['sent_at']) . ' UTC' : null,
            'customer' => [
                'name' => $personal($name, 'name'),
                'email' => $personal($text($data['email'] ?? ''), 'email'),
                'phone' => $personal($text($data['phone_number'] ?? ''), 'phone'),
            ],
            'job_address' => [
                'address' => $personal($text($data['address_line'] ?? ''), 'address'),
                'postcode' => $personal($text($data['post_code'] ?? ''), 'address'),
                'city' => $personal($text($data['locality'] ?? ''), 'address'),
            ],
            'job' => [
                'type_woning' => $text($data['type_woning'] ?? ''),
                'onderdelen' => $text($data['onderdelen'] ?? ''),
                'm2_keuze' => $text($data['m2_keuze'] ?? ''),
                'm2_wand' => $data['wand'] ?? null,
                'm2_plafond' => $data['plafond'] ?? null,
                'daktype' => $text($data['daktype'] ?? ''),
                'ondergrond' => array_values(array_map('strval', is_array($data['ondergrond'] ?? null) ? $data['ondergrond'] : [])),
                'schilderen' => !empty($data['schilderen']),
                'periode_keuze' => $text($data['periode_keuze'] ?? ''),
                'start' => $text($data['start'] ?? ''),
                'eind' => $text($data['eind'] ?? ''),
            ],
            'remarks' => $unmask ? $remarks : (string) EntryMask::scrub($remarks),
            'floor_plan_file' => $text($data['plan_token'] ?? '') !== '',
            'rooms_from_floor_plan' => $rooms,
            'price_indication' => is_array($data['pricing'] ?? null) ? $data['pricing'] : null,
            'quote_sent' => $quote,
        ];
    }
}
