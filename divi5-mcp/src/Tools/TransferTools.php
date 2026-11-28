<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Transfer\Bundle;
use Divi5Mcp\Wp\Transfer\BundleStore;
use Divi5Mcp\Wp\Transfer\Exporter;
use Divi5Mcp\Wp\Transfer\Importer;

/**
 * Moves a design between two sites without Divi Cloud: site A exports one bundle (variables, presets, library items,
 * Theme Builder templates, design system, ACF field groups), the AI client carries it in chunks, site B imports it.
 * The plugin never contacts another site. Group "transfer", off by default: it reads the whole design of a site and
 * can replace it, and is only needed while a design is being moved.
 */
final class TransferTools extends AbstractToolProvider
{
    const GROUP = 'transfer';

    public static function groups(): array
    {
        return [self::GROUP => false];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function guideSections(): array
    {
        return [[
            'id' => 'transfer',
            'title' => 'Moving a design to another site',
            'order' => 48,
            'text' => "Moving a design between two sites (tool group transfer, off by default on both): variables and colours, presets, library items and components, Theme Builder templates, the design system and ACF field groups travel in one bundle; pages, media files, users and settings do not.\n"
                . "- On the site that has the design: export_design_bundle {parts?} stores the bundle for an hour and returns bundle_id, chunk_count, sha256, notes and media (files the other site needs). Fetch every chunk with get_design_bundle_chunk {bundle_id, index}.\n"
                . "- On the other site: send each chunk unchanged with upload_design_bundle_chunk {import_id (from the first answer), index, chunk_count, chunk, chunk_sha256}. When the last one arrived the answer says whether the SHA-256 matches and what the bundle holds. A chunk that was altered on the way is refused: send it again.\n"
                . "- Media: the bundle only names the files ({{site_url}}/wp-content/uploads/...). Bring each one over with import_media or get_upload_link, then pass media_map {reference: new URL on this site} to the import. References you do not map point at this site's own uploads folder and are listed as media_missing.\n"
                . "- import_design_bundle {import_id, dry_run: true}: lists what would be added and what is skipped because it exists; then the same call with expected_state_hash. It never changes existing items.\n"
                . "- import_design_bundle_replace: also overwrites items that exist (same id, label, name or title). Dangerous: the first call returns the plan and a confirmation code, the second call needs the user's go-ahead.\n"
                . "- Every part is written through its own tool path, so the usual snapshots exist: the answer names the restore tool per part. Ids differ between sites: variables, presets and components get the ids of this site and the references inside the bundle follow.\n"
                . "- Not carried over: library items whose root is not a section (the layout validator refuses them), references between variables that are both new, Theme Builder conditions that point at an ID missing here, e-mail addresses and credentials (emptied on export).",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $partNames = array_keys(Bundle::PARTS);
        $parts = ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $partNames], 'description' => 'Parts to take: ' . implode(', ', $partNames) . '. Default: all.'];
        $importId = ['type' => 'string', 'description' => 'import_id from upload_design_bundle_chunk.'];
        $mediaMap = ['type' => 'object', 'description' => 'Media the bundle names => URL of the copy on this site, for example {"{{site_url}}/wp-content/uploads/2026/01/hero.webp": "https://this-site/wp-content/uploads/2026/11/hero.webp"}.', 'additionalProperties' => ['type' => 'string']];

        $registry->register((new Tool(
            'export_design_bundle',
            'Builds one bundle with this site\'s design (variables and colours, presets, published library items and components, Theme Builder templates, design system, ACF field groups; choose with parts) and keeps it for one hour. Returns bundle_id, sha256, size, chunk_count, what each part holds, notes and the media files the other site must get. The bundle holds no users, settings or credentials; this site\'s address is replaced by {{site_url}} and e-mail addresses by {{email}}. Changes nothing on the site.',
            [
                'parts' => $parts,
                'chunk_size' => ['type' => 'integer', 'description' => sprintf('Characters per chunk, %d-%d. Default %d.', Bundle::CHUNK_MIN, Bundle::CHUNK_MAX, Bundle::CHUNK_DEFAULT)],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'export']
        ))->withAuditWhen(static function (): bool {
            return true;
        }));

        $registry->register(new Tool(
            'get_design_bundle_chunk',
            'Returns one chunk of an exported bundle (index 0 .. chunk_count - 1) with its chunk_sha256. Pass chunk_size when export_design_bundle was called with one. Hand each chunk unchanged to upload_design_bundle_chunk on the other site.',
            [
                'bundle_id' => ['type' => 'string', 'description' => 'bundle_id from export_design_bundle.'],
                'index' => ['type' => 'integer', 'description' => 'Chunk number, starting at 0.'],
                'chunk_size' => ['type' => 'integer', 'description' => 'The chunk_size of the export call (default ' . Bundle::CHUNK_DEFAULT . ').'],
            ],
            ['bundle_id', 'index'],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'chunk']
        ));

        $registry->register(new Tool(
            'upload_design_bundle_chunk',
            'Takes one chunk of a bundle exported on another site and keeps it for one hour; nothing on the site changes. The first call (without import_id) starts an import and returns its import_id. When every chunk has arrived the bundle is checked (SHA-256, format, sizes, no serialized PHP) and the answer lists its parts, the media it names and what to call next.',
            [
                'import_id' => ['type' => 'string', 'description' => 'Leave out for the first chunk; then the import_id from that answer.'],
                'index' => ['type' => 'integer', 'description' => 'Chunk number, starting at 0.'],
                'chunk_count' => ['type' => 'integer', 'description' => 'Total number of chunks (from export_design_bundle).'],
                'chunk' => ['type' => 'string', 'description' => 'The chunk text, exactly as get_design_bundle_chunk returned it.'],
                'chunk_sha256' => ['type' => 'string', 'description' => 'chunk_sha256 from get_design_bundle_chunk; a chunk that does not match is refused.'],
            ],
            ['index', 'chunk_count', 'chunk'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'upload']
        ));

        $registry->register(new Tool(
            'import_design_bundle',
            'Adds what an uploaded bundle holds and this site does not have yet; anything that exists here (same id, label, name or title) is skipped and nothing existing is changed. Call with dry_run: true first: the plan lists every item as add or skip with the reason, the media to bring over and state_hash; then call again with expected_state_hash. Every part is written through its own tool path, with its usual validation and snapshots.',
            [
                'import_id' => $importId,
                'parts' => $parts,
                'media_map' => $mediaMap,
                'dry_run' => ['type' => 'boolean', 'description' => 'true: only the plan, nothing is written.'],
                'expected_state_hash' => ['type' => 'string', 'description' => 'state_hash from the dry run (required unless dry_run).'],
            ],
            ['import_id'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'importAdd']
        ));

        $registry->register((new Tool(
            'import_design_bundle_replace',
            'Imports an uploaded bundle and OVERWRITES what exists here under the same id, label, name or title: variables and colours, presets, library items, Theme Builder templates (the default template changes the whole site), the design system and field groups; the rest is added. The preview lists every item as add, replace or skip. Each part is snapshotted by its own tool path first and the answer names the restore tool per part.',
            [
                'import_id' => $importId,
                'parts' => $parts,
                'media_map' => $mediaMap,
                'dry_run' => ['type' => 'boolean', 'description' => 'true: only the plan, nothing is written (also after the confirmation code).'],
            ],
            ['import_id'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'manage_options',
            [self::class, 'importReplace'],
            [self::class, 'previewReplace']
        ))->withConfirmationBinding([self::class, 'replaceBinding']));
    }

    // ------------------------------------------------------------------ export

    public static function export(array $args): array
    {
        $parts = self::partsArg($args, array_keys(Bundle::PARTS));
        $built = Exporter::build($parts);
        try {
            $text = Bundle::pack($built['payload']);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        if (strlen($text) > Bundle::MAX_BYTES) {
            throw new ToolException(sprintf('The bundle would be %d bytes; at most %d can be carried. Export fewer parts per bundle (parts: ["library"], then the others).', strlen($text), Bundle::MAX_BYTES));
        }
        $size = Bundle::chunkSize($args['chunk_size'] ?? null);
        $stored = BundleStore::putExport($text);
        $media = [];
        foreach ($built['media'] as $ref) {
            $media[] = ['reference' => $ref, 'url_on_this_site' => str_replace(Bundle::SITE, rtrim((string) home_url(), '/'), $ref)];
        }
        return [
            'bundle_id' => $stored['id'],
            'expires_at' => gmdate('c', $stored['expires']),
            'sha256' => substr($text, strpos($text, '"sha256":"') + 10, 64),
            'bytes' => strlen($text),
            'chunk_size' => $size,
            'chunk_count' => Bundle::chunkCount($text, $size),
            'parts' => $built['counts'] === [] ? new \stdClass() : $built['counts'],
            'notes' => $built['notes'],
            'media' => $media,
            'next_step' => 'Fetch every chunk with get_design_bundle_chunk {bundle_id, index' . ($size !== Bundle::CHUNK_DEFAULT ? ', chunk_size: ' . $size : '') . '} and pass each one unchanged, with its chunk_sha256, to upload_design_bundle_chunk on the other site. Bring the media files over with import_media (url_on_this_site is the source) and give the import a media_map.',
        ];
    }

    public static function chunk(array $args): array
    {
        $text = BundleStore::export(isset($args['bundle_id']) && is_string($args['bundle_id']) ? $args['bundle_id'] : '');
        $size = Bundle::chunkSize($args['chunk_size'] ?? null);
        $index = ContentTools::intArg($args, 'index', -1);
        $chunk = Bundle::chunk($text, $size, $index);
        if ($chunk === null) {
            throw new ToolException(sprintf('No chunk %d: this bundle has %d chunk(s) of %d characters (index 0 .. %d).', $index, Bundle::chunkCount($text, $size), $size, Bundle::chunkCount($text, $size) - 1));
        }
        return ['index' => $index, 'chunk_count' => Bundle::chunkCount($text, $size), 'chunk_sha256' => Bundle::chunkHash($chunk), 'chunk' => $chunk];
    }

    // ------------------------------------------------------------------ import

    public static function upload(array $args): array
    {
        $chunk = isset($args['chunk']) && is_string($args['chunk']) ? $args['chunk'] : '';
        $given = isset($args['chunk_sha256']) && is_string($args['chunk_sha256']) ? $args['chunk_sha256'] : '';
        if ($given !== '' && !hash_equals(Bundle::chunkHash($chunk), $given)) {
            throw new ToolException('This chunk does not match its chunk_sha256, so it was changed on the way. Fetch it again with get_design_bundle_chunk and send it unchanged. Nothing was stored.');
        }
        $state = BundleStore::addChunk(
            isset($args['import_id']) && is_string($args['import_id']) ? $args['import_id'] : null,
            ContentTools::intArg($args, 'index', -1),
            ContentTools::intArg($args, 'chunk_count', 0),
            $chunk
        );
        $out = ['import_id' => $state['id'], 'received' => count($state['received']), 'chunk_count' => $state['total'], 'missing' => $state['missing'], 'complete' => count($state['missing']) === 0];
        if (!$out['complete']) {
            $out['next_step'] = 'Send the missing chunks with this import_id.';
            return $out;
        }
        try {
            $bundle = self::load($state['id']);
        } catch (ToolException $e) {
            $out['complete'] = false;
            $out['valid'] = false;
            $out['problem'] = $e->getMessage();
            $out['next_step'] = 'Send the chunks again (same import_id overwrites a chunk), or start over without import_id.';
            return $out;
        }
        return $out + ['valid' => true] + self::describe($bundle) + [
            'next_step' => 'Bring the media over (import_media / get_upload_link), then call import_design_bundle {import_id, dry_run: true} to see what would be added. import_design_bundle_replace also overwrites what exists.',
        ];
    }

    /**
     * The checked bundle of an import.
     *
     * @return array{sha256: string, bytes: int, payload: \stdClass, info: array}
     */
    private static function load(string $importId): array
    {
        try {
            $bundle = Bundle::unpack(BundleStore::assembled($importId));
            $bundle['info'] = Bundle::inspect($bundle['payload']);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        return $bundle;
    }

    private static function describe(array $bundle): array
    {
        $info = $bundle['info'];
        $here = (string) ContentTools::diviVersion();
        $warnings = [];
        if ($info['source']['divi_version'] !== '' && $here !== '' && version_compare($info['source']['divi_version'], $here, '>')) {
            $warnings[] = sprintf('The bundle comes from Divi %s; this site runs the older Divi %s, which may not know every attribute.', $info['source']['divi_version'], $here);
        }
        foreach ($info['unknown_parts'] as $name) {
            $warnings[] = sprintf('Part "%s" is not known to this plugin version and will be skipped.', $name);
        }
        foreach ($info['newer_parts'] as $name) {
            $warnings[] = sprintf('Part "%s" has a newer version than this plugin reads and will be skipped; update the plugin here.', $name);
        }
        return [
            'sha256' => $bundle['sha256'],
            'bytes' => $bundle['bytes'],
            'created' => $info['created'],
            'source' => $info['source'],
            'parts' => $info['parts'] === [] ? new \stdClass() : $info['parts'],
            'media' => $info['media'],
            'notes_from_export' => $info['notes'],
            'warnings' => $warnings,
        ];
    }

    public static function importAdd(array $args): array
    {
        $dryRun = ContentTools::boolArg($args, 'dry_run', false);
        $plan = self::plan($args, false);
        if ($dryRun) {
            return self::answer($plan, Importer::run($plan['bundle']['payload'], $plan['parts'], false, true, $plan['media_map']), true, false);
        }
        $expected = ContentTools::strArg($args, 'expected_state_hash');
        if ($expected === null || $expected === '' || !hash_equals($plan['state_hash'], $expected)) {
            throw new ToolException('The site (or the bundle, the parts or the media_map) changed since the dry run, or expected_state_hash is missing. Call import_design_bundle with dry_run: true again and pass its state_hash. Nothing was imported.');
        }
        return self::answer($plan, Importer::run($plan['bundle']['payload'], $plan['parts'], false, false, $plan['media_map']), false, false);
    }

    public static function previewReplace(array $args): array
    {
        $plan = self::plan($args, true);
        $answer = self::answer($plan, Importer::run($plan['bundle']['payload'], $plan['parts'], true, true, $plan['media_map']), true, true);
        $counts = $answer['counts'];
        return [
            'summary' => sprintf(
                'Importing this bundle would REPLACE %d existing item(s), add %d and skip %d on this site. Replaced items take the bundle\'s values; each part is snapshotted first.',
                $counts['replace'],
                $counts['add'],
                $counts['skip']
            ),
        ] + $answer;
    }

    /** The confirmation code only stays valid while the site and the bundle are as the preview saw them. */
    public static function replaceBinding(array $args): string
    {
        return self::plan($args, true)['state_hash'];
    }

    public static function importReplace(array $args): array
    {
        $plan = self::plan($args, true);
        $dryRun = ContentTools::boolArg($args, 'dry_run', false);
        return self::answer($plan, Importer::run($plan['bundle']['payload'], $plan['parts'], true, $dryRun, $plan['media_map']), $dryRun, true);
    }

    /**
     * Everything a call needs: the checked bundle, the parts to take, the media map and the state hash.
     *
     * @return array{bundle: array, parts: string[], media_map: array<string, string>, state_hash: string, import_id: string}
     */
    private static function plan(array $args, bool $replace): array
    {
        $importId = isset($args['import_id']) && is_string($args['import_id']) ? $args['import_id'] : '';
        $bundle = self::load($importId);
        $available = array_keys($bundle['info']['parts']);
        $parts = self::partsArg($args, $available);
        $missing = array_values(array_diff($parts, $available));
        if (count($missing) > 0) {
            throw new ToolException(sprintf('The bundle has no part %s. It holds: %s.', implode(', ', $missing), count($available) > 0 ? implode(', ', $available) : 'nothing this plugin reads'));
        }
        $mediaMap = self::mediaMap($args, $bundle['info']['media']);
        $stateHash = substr(hash('sha256', (string) json_encode([$bundle['sha256'], $parts, $replace, $mediaMap, Importer::stateOf($parts)])), 0, 16);
        return ['bundle' => $bundle, 'parts' => $parts, 'media_map' => $mediaMap, 'state_hash' => $stateHash, 'import_id' => $importId];
    }

    private static function answer(array $plan, array $result, bool $dryRun, bool $replace): array
    {
        $mapped = array_keys($plan['media_map']);
        $missing = [];
        foreach ($plan['bundle']['info']['media'] as $ref) {
            if (!in_array($ref, $mapped, true)) {
                $missing[] = ['reference' => $ref, 'would_point_at' => str_replace(Bundle::SITE, rtrim((string) home_url(), '/'), $ref)];
            }
        }
        $restore = [];
        foreach ($plan['parts'] as $part) {
            $restore[$part] = Importer::RESTORE[$part] ?? '';
        }
        $counts = $result['counts'];
        $out = [
            'dry_run' => $dryRun,
            'imported' => !$dryRun,
            'mode' => $replace ? 'replace existing items' : 'add only',
            'state_hash' => $plan['state_hash'],
            'parts' => $plan['parts'],
            'counts' => $counts,
            'items' => $result['items'],
            'media_missing' => $missing,
        ] + $result['extra'];
        if ($dryRun) {
            $out['summary'] = sprintf('%d item(s) would be added, %d replaced, %d skipped. Nothing was written.', $counts['add'], $counts['replace'], $counts['skip']);
            if (!$replace) {
                $out['next_step'] = 'Show this plan to the user. To import: the same call without dry_run and with expected_state_hash.';
            }
        } else {
            $out['summary'] = sprintf('%d item(s) added, %d replaced, %d skipped, %d failed.', $counts['add'], $counts['replace'], $counts['skip'], $counts['failed']);
            $out['restore_with'] = $restore;
            $out['next_step'] = 'Check the site with get_preview_link. Items marked failed or skipped carry the reason.';
            if ($counts['failed'] === 0) {
                BundleStore::drop($plan['import_id']);
            }
        }
        if (count($missing) > 0) {
            $out['media_note'] = 'These files are named by the bundle and were not mapped: the imported items point at this site\'s own uploads folder for them. Bring each file over (import_media, get_upload_link) and pass media_map, or correct the references afterwards.';
        }
        return $out;
    }

    /**
     * @param string[] $default
     * @return string[]
     */
    private static function partsArg(array $args, array $default): array
    {
        if (!array_key_exists('parts', $args) || $args['parts'] === null || $args['parts'] === []) {
            return $default;
        }
        if (!is_array($args['parts'])) {
            throw new ToolException('"parts" must be a list of part names: ' . implode(', ', array_keys(Bundle::PARTS)) . '.');
        }
        $parts = [];
        foreach ($args['parts'] as $part) {
            if (!is_string($part) || !isset(Bundle::PARTS[$part])) {
                throw new ToolException(sprintf('Unknown part %s. Valid: %s.', is_scalar($part) ? '"' . $part . '"' : gettype($part), implode(', ', array_keys(Bundle::PARTS))));
            }
            $parts[] = $part;
        }
        // Always in the import order.
        return array_values(array_intersect(array_keys(Bundle::PARTS), $parts));
    }

    /**
     * @param string[] $known the media references of the bundle
     * @return array<string, string>
     */
    private static function mediaMap(array $args, array $known): array
    {
        $map = $args['media_map'] ?? null;
        if ($map === null || $map === []) {
            return [];
        }
        if (!is_array($map)) {
            throw new ToolException('"media_map" must be an object {media reference from the bundle: URL on this site}.');
        }
        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $out = [];
        foreach ($map as $ref => $url) {
            if (!in_array((string) $ref, $known, true)) {
                throw new ToolException(sprintf('media_map: "%s" is not a media file this bundle names. The bundle names: %s.', (string) $ref, count($known) > 0 ? implode(', ', array_slice($known, 0, 20)) : 'none'));
            }
            $urlHost = is_string($url) ? strtolower((string) wp_parse_url($url, PHP_URL_HOST)) : '';
            if (!is_string($url) || preg_match('~^https?://[^\s"\'<>]+\z~i', $url) !== 1 || $urlHost !== $host) {
                throw new ToolException(sprintf('media_map: the URL for "%s" must be an http(s) address on this site (%s), for example the url import_media returned.', (string) $ref, $host));
            }
            $out[(string) $ref] = $url;
        }
        ksort($out);
        return $out;
    }
}
