<?php
namespace Divi5Mcp\Wp\Tracking;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Tracking\ReportRules;
use Divi5Mcp\Tracking\SiteKitRules;

/**
 * Search Console and Analytics reports, asked from Site Kit itself: its own module classes run the data request, the
 * same call its dashboard makes. Site Kit decides which stored Google authorisation it uses (the WordPress user's own,
 * or the module owner's when the dashboard is shared with the user's role). This code never reads, stores or sends a
 * token.
 *
 * Why not Site Kit's REST route: Site Kit binds its objects to the WordPress user it sees on "init". A request that
 * signs in with an application password is only recognised when the REST API starts, after that, so to the running
 * Site Kit nobody is logged in and it finds no token. A Modules object built here for the current user is what Site
 * Kit builds for itself (its constructors register no hooks).
 */
final class SiteKitReports
{
    /** The capabilities Site Kit's own data route asks for (one of them). */
    const VIEW_CAPS = ['googlesitekit_setup', 'googlesitekit_view_posts_insights'];

    /** @throws ToolException */
    private static function requireModule(string $slug): array
    {
        if (SiteKit::version() === null) {
            throw Support::missing(SiteKit::NAME, SiteKit::SLUG);
        }
        $name = SiteKitRules::MODULES[$slug][0];
        if (!in_array($slug, SiteKit::activeModules(), true)) {
            throw new ToolException(sprintf('The %s module is not active in Site Kit, so there is no report. The owner connects it in wp-admin > Site Kit > Settings > Connect More Services.', $name));
        }
        $settings = SiteKit::moduleSettings($slug);
        if (!SiteKitRules::connected($slug, $settings)) {
            throw new ToolException(sprintf('The %s module is active but not connected to a Google property yet. The owner finishes that in wp-admin > Site Kit > Settings.', $name));
        }
        return $settings;
    }

    private static function refused(string $code, string $message): ToolException
    {
        return new ToolException('Site Kit did not give this report to the WordPress user these tools run as (' . $code . ($message === '' ? '' : ': ' . $message) . '). Site Kit only shows reports to a user who has signed in to Google in Site Kit themselves (wp-admin > Site Kit), or whose role was given access by the owner under Site Kit > dashboard sharing. get_tracking_status shows "connected_account".');
    }

    /**
     * @param array<string, mixed> $params
     * @return mixed the datapoint's answer as plain arrays
     * @throws ToolException
     */
    private static function fetch(string $slug, string $datapoint, array $params)
    {
        if (!class_exists('Google\\Site_Kit\\Core\\Modules\\Modules') || !class_exists('Google\\Site_Kit\\Core\\Storage\\User_Options')) {
            throw new ToolException('This Site Kit version is built differently from the one these tools know (1.192); the report cannot be asked.');
        }
        if (!current_user_can(self::VIEW_CAPS[0]) && !current_user_can(self::VIEW_CAPS[1])) {
            throw self::refused('this user may not view Site Kit data', '');
        }
        try {
            $context = \Google\Site_Kit\Plugin::instance()->context();
            $modules = new \Google\Site_Kit\Core\Modules\Modules($context, null, new \Google\Site_Kit\Core\Storage\User_Options($context, get_current_user_id()));
            $data = $modules->get_module($slug)->get_data($datapoint, $params);
        } catch (\Throwable $e) {
            throw new ToolException('Site Kit could not run the report (' . get_class($e) . ').');
        }
        if (is_wp_error($data)) {
            $code = (string) $data->get_error_code();
            $message = ReportRules::mask(wp_strip_all_tags((string) $data->get_error_message()));
            $details = $data->get_error_data();
            $status = is_array($details) && isset($details['status']) ? (int) $details['status'] : 0;
            if (in_array($code, ['missing_required_scopes', 'unauthorized_client', 'access_token_not_received', 'invalid_grant', 'forbidden'], true) || in_array($status, [401, 403], true)) {
                throw self::refused($code, $message);
            }
            throw new ToolException('Site Kit could not get the report from Google (' . $code . ': ' . $message . ').');
        }
        return json_decode((string) wp_json_encode($data), true);
    }

    public static function searchConsole(array $args): array
    {
        Support::onlyArgs($args, ['start_date', 'end_date', 'days', 'dimensions', 'limit', 'page_url']);
        $range = ReportRules::range($args, time());
        $dimensions = ReportRules::listArg($args['dimensions'] ?? null, ReportRules::SEARCH_DIMENSIONS, 'dimensions', ['query'], 2);
        $limit = ReportRules::limit($args['limit'] ?? null);
        $params = ['startDate' => $range['start'], 'endDate' => $range['end'], 'dimensions' => implode(',', $dimensions), 'limit' => $limit];
        if (isset($args['page_url'])) {
            $url = is_string($args['page_url']) ? trim($args['page_url']) : '';
            if ($url === '' || wp_parse_url($url, PHP_URL_HOST) !== wp_parse_url(home_url('/'), PHP_URL_HOST)) {
                throw new ToolException('"page_url" must be a full URL on this site.');
            }
            $params['url'] = $url;
        }
        $settings = self::requireModule('search-console');
        $shaped = ReportRules::searchRows(self::fetch('search-console', 'searchanalytics', $params), $dimensions, $limit);
        return [
            'property' => (string) ($settings['propertyID'] ?? ''),
            'range' => $range,
            'dimensions' => $dimensions,
            'rows' => $shaped['rows'],
            'totals_of_these_rows' => $shaped['totals_of_these_rows'],
            'note' => 'Aggregated Google Search numbers of the top rows (Google leaves out rare queries to protect privacy, so the rows do not add up to the property total). Search Console data is two to three days behind.',
        ];
    }

    public static function analytics(array $args): array
    {
        Support::onlyArgs($args, ['start_date', 'end_date', 'days', 'dimensions', 'metrics', 'limit']);
        $range = ReportRules::range($args, time());
        $dimensions = ReportRules::listArg($args['dimensions'] ?? null, ReportRules::ANALYTICS_DIMENSIONS, 'dimensions', [], 2);
        $metrics = ReportRules::listArg($args['metrics'] ?? null, ReportRules::ANALYTICS_METRICS, 'metrics', ['totalUsers', 'sessions', 'screenPageViews'], 5);
        if ($metrics === []) {
            throw new ToolException('"metrics" needs at least one out of: ' . implode(', ', ReportRules::ANALYTICS_METRICS) . '.');
        }
        $limit = ReportRules::limit($args['limit'] ?? null);
        $settings = self::requireModule('analytics-4');
        $params = ['startDate' => $range['start'], 'endDate' => $range['end'], 'metrics' => implode(',', $metrics), 'limit' => $limit];
        if ($dimensions !== []) {
            $params['dimensions'] = implode(',', $dimensions);
            $params['orderby'] = in_array('date', $dimensions, true)
                ? [['dimension' => ['dimensionName' => 'date'], 'desc' => false]]
                : [['metric' => ['metricName' => $metrics[0]], 'desc' => true]];
        }
        $shaped = ReportRules::analyticsRows(self::fetch('analytics-4', 'report', $params), $limit);
        return [
            'property_id' => (string) ($settings['propertyID'] ?? ''),
            'measurement_id' => (string) ($settings['measurementID'] ?? ''),
            'range' => $range,
            'dimensions' => $dimensions,
            'metrics' => $metrics,
            'rows' => $shaped['rows'],
            'totals' => Support::map($shaped['totals']),
            'row_count' => $shaped['row_count'],
            'note' => 'Aggregated Analytics numbers only (no user-level data). With consent mode, Google may model part of the numbers.',
        ];
    }
}
