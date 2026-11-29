<?php
namespace Divi5Mcp\Offerte;

/**
 * The tracking preview of Offerte Wizard (pure): a made-up request to feed the plugin's own TrackingPayload::build(),
 * and the calls the wizard's script makes with the result (assets/wizard.js, Wizard.prototype.track, version 1.10.1).
 */
final class PreviewRules
{
    const SAMPLE_REQUEST_ID = 123;
    const SAMPLE_NOTE = 'Sample values: a made-up customer (Jan Jansen), 80 m2 of walls and 40 m2 of ceilings with painting, priced with this site\'s prices per m2, request number 123. No real request is read.';

    /**
     * A clean request as the plugin's SubmissionBuilder::build() makes it, without a price.
     *
     * @return array<string, mixed>
     */
    public static function sample(bool $withSizes = true): array
    {
        return [
            'type_woning' => 'renovatie',
            'onderdelen' => 'beide',
            'm2_keuze' => $withSizes ? 'ja' : 'nee',
            'wand' => $withSizes ? 80.0 : null,
            'plafond' => $withSizes ? 40.0 : null,
            'daktype' => $withSizes ? 'plat' : '',
            'ondergrond' => $withSizes ? [] : ['gips'],
            'schilderen' => true,
            'periode_keuze' => '3m',
            'start' => '',
            'eind' => '',
            'first_name' => 'Jan',
            'last_name' => 'Jansen',
            'email' => 'jan.jansen@example.com',
            'phone_number' => '0612345678',
            'address_line' => 'Voorbeeldstraat 1',
            'locality' => 'Utrecht',
            'post_code' => '3511 AB',
            'beschrijving' => '',
            'plan_token' => '',
            'rooms' => [],
            'pricing' => null,
        ];
    }

    /**
     * What the wizard does in the browser after a successful request.
     *
     * @param array<string, mixed> $settings the effective tracking settings
     * @param array<string, mixed> $parameters the result of the plugin's TrackingPayload::build()
     * @return array<int, array{call: string, arguments: array|string}>
     */
    public static function calls(array $settings, array $parameters): array
    {
        $mode = (string) ($settings['tracking'] ?? 'uit');
        if ($mode === 'uit') {
            return [];
        }
        $layer = (string) ($settings['tracking_datalayer_name'] ?? 'dataLayer');
        $names = [(string) ($settings['tracking_event'] ?? '')];
        $extra = (string) ($settings['tracking_event_extra'] ?? '');
        if ($extra !== '' && $extra !== $names[0]) {
            $names[] = $extra;
        }
        $calls = [];
        foreach ($names as $name) {
            $calls[] = ['call' => 'window.' . $layer . '.push', 'arguments' => $parameters + ['event' => $name]];
            if ($mode === 'gtag') {
                $calls[] = ['call' => 'gtag (only when a gtag function exists on the page)', 'arguments' => ['event', $name, $parameters === [] ? new \stdClass() : $parameters]];
            }
        }
        return $calls;
    }

    /**
     * Parameters that carry personal data: those that disappear when the personal-data switch is off.
     *
     * @param array<string, mixed> $withSwitch parameters built with the switch on
     * @param array<string, mixed> $withoutSwitch parameters built with the switch off
     * @return string[]
     */
    public static function personal(array $withSwitch, array $withoutSwitch): array
    {
        return array_values(array_diff(array_keys($withSwitch), array_keys($withoutSwitch)));
    }

    /** How and when the event fires, in words. @return string[] */
    public static function notes(array $settings): array
    {
        $mode = (string) ($settings['tracking'] ?? 'uit');
        $notes = [
            'The event fires exactly once per successful request, at the moment the server confirmed it: never for a step in between or a failed request; a double click or reload does not repeat it.',
            'A parameter without a value is left out. Without a calculated price (the visitor does not know the sizes) the value and currency parameters are missing: see parameters_without_price.',
            'The wizard also fires the DOM event "offerte-wizard:submitted" with the same data.',
        ];
        if ($mode === 'gtag') {
            $notes[] = 'Mode "gtag": the data layer push always happens; gtag("event", ...) only when the page has a gtag function (Site Kit or a gtag.js snippet).';
        }
        if ($mode === 'uit') {
            array_unshift($notes, 'Tracking is OFF: nothing is sent. The parameters show what the event would carry once tracking is "datalayer" or "gtag".');
        }
        return $notes;
    }
}
