<?php
namespace Divi5Mcp\ThemeBuilder;

/**
 * Finds enabled templates that would apply to the same target as a candidate template. A conflict is a warning,
 * never a refusal: Divi's priority rule still decides (Conditions::PRIORITY_RULE). Pure.
 */
final class Conflicts
{
    /**
     * @param array[] $views    all templates (TemplateView shape); the candidate itself (same id) is skipped
     * @param array   $candidate TemplateView shape (id 0 for a new template)
     * @return array{conflicts: array<int, array{condition: string, template_id: int, template_title: string, message: string}>, overlaps: array<int, array{condition: string, template_id: int, other_condition: string, message: string}>}
     */
    public static function find(array $views, array $candidate): array
    {
        $out = ['conflicts' => [], 'overlaps' => []];
        if (!$candidate['enabled'] || $candidate['default']) {
            return $out;
        }
        $name = self::name($candidate);
        foreach ($views as $other) {
            if ((int) $other['id'] === (int) $candidate['id'] && (int) $candidate['id'] > 0) {
                continue;
            }
            if (!$other['enabled'] || $other['default']) {
                continue;
            }
            $otherName = self::name($other);
            foreach ($candidate['use_on'] as $cond) {
                if (in_array($cond, $other['use_on'], true)
                    && !in_array($cond, $other['exclude_from'], true)
                    && !in_array($cond, $candidate['exclude_from'], true)) {
                    $out['conflicts'][] = [
                        'condition' => $cond,
                        'template_id' => (int) $other['id'],
                        'template_title' => (string) $other['title'],
                        'message' => sprintf(
                            'Conflict: %s and %s both use condition "%s" (%s) and are both enabled. Only one of them is shown there; Divi\'s tie-break for identical conditions is not verified. Remove the condition from one of them, add it to exclude_from, or disable one.',
                            $name,
                            $otherName,
                            $cond,
                            rtrim(Conditions::explain($cond), '.')
                        ),
                    ];
                    continue;
                }
                foreach ($other['use_on'] as $otherCond) {
                    $wide = Conditions::covers($otherCond, $cond);
                    $narrow = Conditions::covers($cond, $otherCond);
                    if (!$wide && !$narrow) {
                        continue;
                    }
                    $out['overlaps'][] = [
                        'condition' => $cond,
                        'template_id' => (int) $other['id'],
                        'other_condition' => $otherCond,
                        'message' => sprintf(
                            'Overlap (not a conflict): %s uses "%s" and %s uses "%s". Where both match, the more specific condition (higher priority) wins: %s.',
                            $name,
                            $cond,
                            $otherName,
                            $otherCond,
                            $wide ? $name : $otherName
                        ),
                    ];
                }
            }
        }
        return $out;
    }

    private static function name(array $view): string
    {
        $title = trim((string) $view['title']);
        $id = (int) $view['id'];
        return 'template ' . ($title !== '' ? '"' . $title . '" ' : '') . ($id > 0 ? '(ID ' . $id . ')' : '(new)');
    }
}
