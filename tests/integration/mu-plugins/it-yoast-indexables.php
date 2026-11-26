<?php
/**
 * Test-only: Yoast SEO stores its indexables only on a production site (WP_ENVIRONMENT_TYPE; the test stack is
 * "local"), and otherwise builds them on the fly. Real sites are production, so the stack makes Yoast store them,
 * and the yoast.* scenarios can check that a write through set_seo reaches the stored indexable.
 * The filter is Yoast's own; without Yoast SEO it does nothing.
 */
add_filter('Yoast\\WP\\SEO\\should_index_indexables', '__return_true');
