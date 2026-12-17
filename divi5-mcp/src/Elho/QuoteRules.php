<?php
namespace Divi5Mcp\Elho;

use Divi5Mcp\Forms\EntryMask;
use Divi5Mcp\Layout\Node;

/**
 * Quote requests of "Elho Modules for Divi 5" (pure): counts for the summary, one stored request with the visitor's
 * details masked, and the quote forms in a layout with their mail settings. A request is a row of the plugin's table
 * elho_quote_submissions (QuoteModule::install_table(), version 3.4.12): id, created_at (site time), customer_name,
 * customer_email, payload (JSON {field key: answer}) and page_url. The table has no status and no form id.
 */
final class QuoteRules
{
    const MODULE = 'elho/quote';
    const RECIPIENT_FIELD = 'recipientEmail';
    const EVENT = 'elho_quote_submit';
    const MAX_PER_PAGE = 25;
    const MAX_PAGES_LISTED = 20;
    const OLD_DAYS = 365;
    const PERSONAL_DATA_NOTE = 'These are quote requests: personal data of the people who asked for a quote. Use them only for what the user asked, do not copy them into pages, files, other tools or other conversations, and do not keep them longer than this task.';
    /** Field keys that hold who the visitor is; their answers are masked. */
    const PERSONAL_KEY = '/(name|naam|mail|phone|tel|mobiel|mobile|gsm|adres|address|straat|street|huisnummer|postcode|zip|plaats|city|stad|woon|birth|geboorte|iban|bsn|kvk|bedrijf|company)/i';

    /**
     * @param array<int, array{time: int, page_url: string}> $rows time as a Unix timestamp
     * @return array<string, mixed>
     */
    public static function summary(array $rows, int $now): array
    {
        $out = ['counted' => count($rows), 'last_7_days' => 0, 'last_30_days' => 0, 'older_than_a_year' => 0, 'per_page' => []];
        $pages = [];
        foreach ($rows as $row) {
            $age = $now - (int) $row['time'];
            if ($age <= 7 * 86400) {
                $out['last_7_days']++;
            }
            if ($age <= 30 * 86400) {
                $out['last_30_days']++;
            }
            if ($age > self::OLD_DAYS * 86400) {
                $out['older_than_a_year']++;
            }
            $path = self::pagePath((string) $row['page_url']);
            $pages[$path] = ($pages[$path] ?? 0) + 1;
        }
        arsort($pages);
        $listed = 0;
        $other = 0;
        foreach ($pages as $path => $count) {
            if ($listed < self::MAX_PAGES_LISTED) {
                $out['per_page'][] = ['page' => (string) $path, 'requests' => $count];
                $listed++;
            } else {
                $other += $count;
            }
        }
        if ($other > 0) {
            $out['per_page'][] = ['page' => '(other pages)', 'requests' => $other];
        }
        return $out;
    }

    /** The path of the page a request came from, without the site address and the query string. */
    public static function pagePath(string $url): string
    {
        $path = parse_url(trim($url), PHP_URL_PATH);
        return is_string($path) && $path !== '' ? $path : '/';
    }

    /**
     * @param array{id: mixed, created_at: mixed, customer_name: mixed, customer_email: mixed, payload: mixed, page_url: mixed} $row
     * @return array<string, mixed>
     */
    public static function row(array $row, bool $unmask): array
    {
        $text = static function ($value): string {
            return is_scalar($value) ? (string) $value : '';
        };
        $name = $text($row['customer_name'] ?? '');
        $email = $text($row['customer_email'] ?? '');
        $payload = json_decode($text($row['payload'] ?? ''), true);
        $answers = [];
        $readable = is_array($payload);
        foreach ($readable ? $payload : [] as $key => $value) {
            $key = (string) $key;
            $value = is_array($value) ? implode(', ', array_map($text, $value)) : $text($value);
            $answers[$key] = $unmask ? $value : self::maskAnswer($key, $value, $name, $email);
        }
        $out = [
            'id' => (int) $text($row['id'] ?? 0),
            'date' => $text($row['created_at'] ?? ''),
            'customer' => [
                'name' => $unmask || $name === '' ? $name : (string) EntryMask::mask($name, 'name'),
                'email' => $unmask || $email === '' ? $email : (string) EntryMask::mask($email, 'email'),
            ],
            'page' => self::pagePath($text($row['page_url'] ?? '')),
            'answers' => $answers === [] ? new \stdClass() : $answers,
        ];
        if (!$readable) {
            $out['unreadable'] = 'The stored answers could not be read.';
        }
        return $out;
    }

    /** One answer, masked: a personal field by its kind, every other answer with addresses and numbers taken out. */
    public static function maskAnswer(string $key, string $value, string $name = '', string $email = ''): string
    {
        if ($value === '') {
            return '';
        }
        if (($name !== '' && $value === $name)) {
            return (string) EntryMask::mask($value, 'name');
        }
        if (($email !== '' && $value === $email) || (strpos($value, '@') !== false && strpos($value, ' ') === false)) {
            return (string) EntryMask::mask($value, 'email');
        }
        if (preg_match(self::PERSONAL_KEY, $key) === 1) {
            if (preg_match('/(mail)/i', $key) === 1) {
                return (string) EntryMask::mask($value, 'email');
            }
            if (preg_match('/(phone|tel|mobiel|mobile|gsm)/i', $key) === 1) {
                return (string) EntryMask::mask($value, 'phone');
            }
            if (preg_match('/(name|naam)/i', $key) === 1) {
                return (string) EntryMask::mask($value, 'name');
            }
            return EntryMask::MASK;
        }
        return (string) EntryMask::scrub($value);
    }

    /**
     * The quote forms in a layout.
     *
     * @param Node[] $roots
     * @return array<int, array{path: string, recipient: string, confirmation: bool, fields: int}>
     */
    public static function forms(array $roots): array
    {
        $out = [];
        self::walk($roots, '', $out);
        return $out;
    }

    /** @param Node[] $nodes @param array<int, array<string, mixed>> $out */
    private static function walk(array $nodes, string $prefix, array &$out): void
    {
        $i = 0;
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                continue;
            }
            $path = $prefix . $i;
            $i++;
            if ((string) $node->name === self::MODULE) {
                $attrs = $node->attrs === null ? [] : json_decode((string) json_encode($node->attrs, JSON_INVALID_UTF8_SUBSTITUTE), true);
                $attrs = is_array($attrs) ? $attrs : [];
                $fields = 0;
                foreach ($node->children as $child) {
                    $fields += $child->isBlock() ? 1 : 0;
                }
                $out[] = [
                    'path' => $path,
                    'recipient' => trim(self::field($attrs, self::RECIPIENT_FIELD)),
                    // QuoteModule::config_from_attrs(): the confirmation to the visitor is on unless the field says otherwise.
                    'confirmation' => in_array(self::field($attrs, 'confirmationEnabled'), ['', 'yes'], true),
                    'fields' => $fields,
                ];
            }
            self::walk($node->children, $path . '.', $out);
        }
    }

    /** The desktop value of a module field, '' when it is not set. */
    private static function field(array $attrs, string $key): string
    {
        $value = $attrs[$key]['innerContent']['desktop']['value'] ?? '';
        return is_scalar($value) ? (string) $value : '';
    }
}
