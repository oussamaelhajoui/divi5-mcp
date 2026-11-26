<?php
/**
 * Plugin Name: Fake Gravity Forms (integration tests, scenario 45)
 * Description: Stands in for Gravity Forms and its Google Analytics Add-On, which are paid plugins and cannot be
 * installed in the test stack. It implements only the documented calls divi5-mcp uses, with the documented signatures
 * and return values (docs.gravityforms.com: "Getting / Creating / Updating Forms with the GFAPI", "Searching and
 * Getting Entries with the GFAPI", "Managing Add-On Feeds with the GFAPI"). It is NOT the real plugin: what the real
 * one does beyond these documents is listed as assumptions in the report of the feature.
 *
 * - option it_fake_gf: "on" defines GFAPI, GFForms, GFCommon, GFFormsModel, GF_Field and RGCurrency. Default off.
 * - option it_fake_gf_ga: "on" (with it_fake_gf) also defines GF_Google_Analytics. Default off.
 * - options it_gf_forms / it_gf_entries / it_gf_feeds / it_gf_seq: the stored forms, entries, feeds and id counters.
 * - option it_fake_gf_akismet: "on" makes GFCommon::akismet_enabled() answer true.
 * - table {prefix}gf_form_view (form_id, date_created, ip, count): made by the scenario that tests views.
 */
if (!defined('ABSPATH')) {
    return;
}

// Everything sits inside this block: PHP declares top-level classes before it runs the file, so a "return" above them
// would not keep them from existing.
if (get_option('it_fake_gf', 'off') === 'on') {
    // Like the real GF_Field: a form's fields are objects with dynamic public properties, not arrays.
    #[AllowDynamicProperties]
    class GF_Field implements ArrayAccess
    {
        private $_context_properties = ['not part of the field'];

        public function __construct(array $properties = [])
        {
            foreach ($properties as $key => $value) {
                $this->{$key} = $value;
            }
        }

        #[ReturnTypeWillChange]
        public function offsetExists($offset)
        {
            return isset($this->{$offset});
        }

        #[ReturnTypeWillChange]
        public function offsetGet($offset)
        {
            return isset($this->{$offset}) ? $this->{$offset} : null;
        }

        #[ReturnTypeWillChange]
        public function offsetSet($offset, $value)
        {
            $this->{$offset} = $value;
        }

        #[ReturnTypeWillChange]
        public function offsetUnset($offset)
        {
            unset($this->{$offset});
        }
    }

    class GFForms
    {
        public static $version = '3.2.3.1';
    }

    class GFCommon
    {
        public static $version = '3.2.3.1';

        public static function akismet_enabled($form_id)
        {
            return get_option('it_fake_gf_akismet', 'off') === 'on';
        }
    }

    class RGCurrency
    {
        public static function get_currencies()
        {
            return ['USD' => ['name' => 'U.S. Dollar'], 'EUR' => ['name' => 'Euro'], 'GBP' => ['name' => 'Pound Sterling']];
        }
    }

    class GFFormsModel
    {
        public static function get_form_view_table_name()
        {
            global $wpdb;
            return $wpdb->prefix . 'gf_form_view';
        }

        /** Deletes the values every entry of the form holds for one field (and its inputs). */
        public static function delete_field_values($form_id, $field_id)
        {
            $entries = GFAPI::it_store('it_gf_entries');
            foreach ($entries as $id => $entry) {
                if ((int) $entry['form_id'] !== (int) $form_id) {
                    continue;
                }
                foreach (array_keys($entry) as $key) {
                    if ((string) $key === (string) $field_id || strpos((string) $key, $field_id . '.') === 0) {
                        unset($entries[$id][$key]);
                    }
                }
            }
            update_option('it_gf_entries', $entries, false);
        }
    }

    class GFAPI
    {
        public static function it_store($option)
        {
            $stored = get_option($option, []);
            return is_array($stored) ? $stored : [];
        }

        private static function next_id($kind)
        {
            $seq = self::it_store('it_gf_seq');
            $seq[$kind] = (isset($seq[$kind]) ? (int) $seq[$kind] : 0) + 1;
            update_option('it_gf_seq', $seq, false);
            return $seq[$kind];
        }

        private static function hydrate(array $form)
        {
            $max = 0;
            $fields = [];
            foreach (isset($form['fields']) && is_array($form['fields']) ? $form['fields'] : [] as $field) {
                $max = max($max, (int) $field['id']);
                $fields[] = new GF_Field($field);
            }
            $form['fields'] = $fields;
            $form['nextFieldId'] = $max + 1;
            return $form;
        }

        private static function dehydrate(array $form)
        {
            $fields = [];
            foreach (isset($form['fields']) && is_array($form['fields']) ? $form['fields'] : [] as $field) {
                $fields[] = is_object($field) ? get_object_vars($field) : (array) $field;
            }
            $form['fields'] = $fields;
            unset($form['nextFieldId']);
            return $form;
        }

        public static function form_id_exists($form_id)
        {
            return isset(self::it_store('it_gf_forms')[(int) $form_id]);
        }

        public static function get_form($form_id)
        {
            $forms = self::it_store('it_gf_forms');
            return isset($forms[(int) $form_id]) ? self::hydrate($forms[(int) $form_id]) : false;
        }

        public static function get_forms($active = true, $trash = false, $sort_column = 'id', $sort_dir = 'ASC')
        {
            $out = [];
            foreach (self::it_store('it_gf_forms') as $form) {
                if ($active !== null && (bool) $form['is_active'] !== (bool) $active) {
                    continue;
                }
                if ($trash !== null && (bool) $form['is_trash'] !== (bool) $trash) {
                    continue;
                }
                $out[] = self::hydrate($form);
            }
            return $out;
        }

        public static function add_form($form_meta)
        {
            if (!is_array($form_meta) || !$form_meta) {
                return new WP_Error('invalid', 'Invalid form object');
            }
            if (!isset($form_meta['title']) || trim((string) $form_meta['title']) === '') {
                return new WP_Error('missing_title', 'The form title is missing');
            }
            if (!isset($form_meta['fields']) || !is_array($form_meta['fields'])) {
                return new WP_Error('missing_fields', 'The form fields are missing');
            }
            $id = self::next_id('form');
            $form = self::dehydrate($form_meta);
            $form['id'] = $id;
            $form['is_active'] = '1';
            $form['is_trash'] = '0';
            $form['date_created'] = gmdate('Y-m-d H:i:s');
            $form['version'] = GFForms::$version;
            foreach ($form['fields'] as $i => $field) {
                $form['fields'][$i]['formId'] = $id;
            }
            $form += ['notifications' => [], 'confirmations' => []];
            $forms = self::it_store('it_gf_forms');
            $forms[$id] = $form;
            update_option('it_gf_forms', $forms, false);
            return $id;
        }

        public static function update_form($form, $form_id = null)
        {
            if (!is_array($form) || !$form) {
                return new WP_Error('invalid', 'Invalid form object');
            }
            $id = $form_id !== null ? (int) $form_id : (isset($form['id']) ? (int) $form['id'] : 0);
            if ($id < 1) {
                return new WP_Error('missing_form_id', 'Missing form id');
            }
            $forms = self::it_store('it_gf_forms');
            if (!isset($forms[$id])) {
                return new WP_Error('not_found', 'Form not found');
            }
            $new = self::dehydrate($form);
            $new['id'] = $id;
            foreach (['is_active', 'is_trash', 'date_created', 'version'] as $key) {
                $new[$key] = isset($new[$key]) ? ($key === 'is_active' || $key === 'is_trash' ? ((bool) $new[$key] ? '1' : '0') : $new[$key]) : $forms[$id][$key];
            }
            $forms[$id] = $new;
            update_option('it_gf_forms', $forms, false);
            return true;
        }

        public static function update_form_property($form_id, $property_key, $value)
        {
            return self::update_forms_property([$form_id], $property_key, $value);
        }

        public static function update_forms_property($form_ids, $property_key, $value)
        {
            if (!in_array($property_key, ['is_trash', 'is_active', 'title'], true)) {
                return new WP_Error('invalid_property', 'Invalid property');
            }
            $forms = self::it_store('it_gf_forms');
            $rows = 0;
            foreach ((array) $form_ids as $id) {
                if (isset($forms[(int) $id])) {
                    $forms[(int) $id][$property_key] = $property_key === 'title' ? (string) $value : ((bool) $value ? '1' : '0');
                    $rows++;
                }
            }
            update_option('it_gf_forms', $forms, false);
            return $rows;
        }

        private static function search($form_ids, $search_criteria)
        {
            $ids = array_map('intval', (array) $form_ids);
            $status = isset($search_criteria['status']) ? (string) $search_criteria['status'] : null;
            $start = isset($search_criteria['start_date']) ? (string) $search_criteria['start_date'] : null;
            $end = isset($search_criteria['end_date']) ? (string) $search_criteria['end_date'] : null;
            if ($start !== null && strlen($start) === 10) {
                $start .= ' 00:00:00';
            }
            if ($end !== null && strlen($end) === 10) {
                $end .= ' 23:59:59';
            }
            $out = [];
            foreach (self::it_store('it_gf_entries') as $entry) {
                if ($ids !== [0] && !in_array((int) $entry['form_id'], $ids, true)) {
                    continue;
                }
                if ($status !== null && $entry['status'] !== $status) {
                    continue;
                }
                if (($start !== null && $entry['date_created'] < $start) || ($end !== null && $entry['date_created'] > $end)) {
                    continue;
                }
                $out[] = $entry;
            }
            return $out;
        }

        public static function count_entries($form_ids, $search_criteria = [])
        {
            return count(self::search($form_ids, $search_criteria));
        }

        public static function get_entries($form_ids, $search_criteria = [], $sorting = null, $paging = null, &$total_count = null)
        {
            $entries = self::search($form_ids, $search_criteria);
            $direction = isset($sorting['direction']) ? strtoupper((string) $sorting['direction']) : 'DESC';
            usort($entries, function ($a, $b) use ($direction) {
                return $direction === 'ASC' ? (int) $a['id'] - (int) $b['id'] : (int) $b['id'] - (int) $a['id'];
            });
            $total_count = count($entries);
            $offset = isset($paging['offset']) ? (int) $paging['offset'] : 0;
            $size = isset($paging['page_size']) ? (int) $paging['page_size'] : 20;
            return array_slice($entries, $offset, $size);
        }

        public static function get_feeds($feed_ids = null, $form_id = null, $addon_slug = null, $is_active = true)
        {
            $out = [];
            foreach (self::it_store('it_gf_feeds') as $feed) {
                if ($feed_ids !== null && !in_array((int) $feed['id'], array_map('intval', (array) $feed_ids), true)) {
                    continue;
                }
                if ($form_id !== null && !in_array((int) $feed['form_id'], array_map('intval', (array) $form_id), true)) {
                    continue;
                }
                if ($addon_slug !== null && $feed['addon_slug'] !== $addon_slug) {
                    continue;
                }
                if ($is_active !== null && (bool) $feed['is_active'] !== (bool) $is_active) {
                    continue;
                }
                $out[] = $feed;
            }
            return $out ? $out : new WP_Error('not_found', 'Feed not found');
        }

        public static function add_feed($form_id, $feed_meta, $addon_slug)
        {
            if (!is_array($feed_meta)) {
                return new WP_Error('insert_feed_error', 'There was a problem while inserting the feed');
            }
            $id = self::next_id('feed');
            $feeds = self::it_store('it_gf_feeds');
            $feeds[$id] = ['id' => (string) $id, 'form_id' => (string) $form_id, 'is_active' => '1', 'feed_order' => '0', 'meta' => $feed_meta, 'addon_slug' => (string) $addon_slug, 'event_type' => null];
            update_option('it_gf_feeds', $feeds, false);
            return $id;
        }

        public static function update_feed($feed_id, $feed_meta, $form_id = null)
        {
            $feeds = self::it_store('it_gf_feeds');
            // Like $wpdb->update(): no row changes when the feed is missing or the meta is already the same.
            if (!isset($feeds[(int) $feed_id]) || $feeds[(int) $feed_id]['meta'] == $feed_meta) {
                return new WP_Error('not_found', 'Feed not found');
            }
            $feeds[(int) $feed_id]['meta'] = $feed_meta;
            if ($form_id !== null) {
                $feeds[(int) $feed_id]['form_id'] = (string) $form_id;
            }
            update_option('it_gf_feeds', $feeds, false);
            return true;
        }

        public static function update_feed_property($feed_id, $property_name, $property_value)
        {
            $feeds = self::it_store('it_gf_feeds');
            if (!isset($feeds[(int) $feed_id]) || !in_array($property_name, ['form_id', 'is_active', 'feed_order', 'meta', 'addon_slug'], true)) {
                return new WP_Error('not_found', 'Feed not found');
            }
            $feeds[(int) $feed_id][$property_name] = $property_name === 'meta' ? $property_value : (string) $property_value;
            update_option('it_gf_feeds', $feeds, false);
            return true;
        }
    }

    if (get_option('it_fake_gf_ga', 'off') === 'on') {
        class GF_Google_Analytics
        {
            public static function get_instance()
            {
                return new self();
            }

            public function get_plugin_settings()
            {
                return get_option('gravityformsaddon_gravityformsgoogleanalytics_settings', []);
            }
        }
    }
}
