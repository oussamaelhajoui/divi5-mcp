<?php
namespace Divi5Mcp\ThemeBuilder;

/**
 * Which Theme Builder template applies to one page or post, by Divi's priority rule (Conditions::PRIORITY_RULE).
 * Pure: the templates come in as TemplateView arrays and the post as plain facts. When two templates match with the
 * same priority the first in the list is taken; Divi's own tie-break was not verified.
 */
final class TemplateMatch
{
    /**
     * @param array[] $views TemplateView arrays, in Theme Builder order
     * @param array{id: int, post_type: string, front_page?: bool, ancestors?: int[], terms?: array<string, int[]>} $post
     * @return array|null the template that applies (the default template when no other matches), null when none does
     */
    public static function forPost(array $views, array $post): ?array
    {
        $best = null;
        $bestPriority = -1;
        foreach ($views as $view) {
            if (!empty($view['default']) || empty($view['enabled']) || (string) $view['status'] !== 'publish') {
                continue;
            }
            if (self::best((array) $view['exclude_from'], $post) !== null) {
                continue;
            }
            $priority = self::best((array) $view['use_on'], $post);
            if ($priority !== null && $priority > $bestPriority) {
                $best = $view;
                $bestPriority = $priority;
            }
        }
        if ($best !== null) {
            return $best;
        }
        $default = TemplateView::defaultOf($views);
        return $default !== null && !empty($default['enabled']) && (string) $default['status'] === 'publish' ? $default : null;
    }

    /**
     * The layout a template shows in an area.
     *
     * @return array{state: string, layout_id: int} state: "layout" (a Theme Builder layout), "hidden" (the template
     *         switches the area off) or "theme" (no layout: the theme's own header or footer)
     */
    public static function area(?array $view, string $area): array
    {
        if ($view === null || !isset($view['layouts'][$area])) {
            return ['state' => 'theme', 'layout_id' => 0];
        }
        $layout = $view['layouts'][$area];
        if (empty($layout['enabled'])) {
            return ['state' => 'hidden', 'layout_id' => 0];
        }
        return (int) $layout['id'] > 0 ? ['state' => 'layout', 'layout_id' => (int) $layout['id']] : ['state' => 'theme', 'layout_id' => 0];
    }

    /**
     * The highest priority among the conditions that match the post, null when none matches.
     *
     * @param string[] $conditions
     */
    private static function best(array $conditions, array $post): ?int
    {
        $best = null;
        foreach ($conditions as $condition) {
            $c = Conditions::parse((string) $condition);
            if ($c === null || !self::matches($c, $post)) {
                continue;
            }
            $priority = $c['priority'] === null ? 0 : (int) $c['priority'];
            if ($best === null || $priority > $best) {
                $best = $priority;
            }
        }
        return $best;
    }

    /** @param array<string, mixed> $c a parsed condition */
    private static function matches(array $c, array $post): bool
    {
        $type = isset($post['post_type']) ? (string) $post['post_type'] : '';
        $id = isset($post['id']) ? (int) $post['id'] : 0;
        switch ($c['kind']) {
            case 'homepage':
                return !empty($post['front_page']);
            case 'post_id':
                return $c['post_type'] === $type && (int) $c['object_id'] === $id;
            case 'post_children':
                return $c['post_type'] === $type && in_array((int) $c['object_id'], array_map('intval', isset($post['ancestors']) ? (array) $post['ancestors'] : []), true);
            case 'post_with_term':
                $terms = isset($post['terms'][$c['taxonomy']]) ? (array) $post['terms'][$c['taxonomy']] : [];
                return in_array((int) $c['object_id'], array_map('intval', $terms), true);
            case 'post_type_all':
                return $c['post_type'] === $type;
        }
        return false;
    }
}
