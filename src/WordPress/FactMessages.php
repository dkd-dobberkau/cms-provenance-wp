<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

use CmsProvenance\WordPress\Facts\FactProblem;

/**
 * Translates the problems of src/Facts, which stays framework-free and
 * reports codes (FactProblem), into the editor's language.
 */
final class FactMessages
{
    /** The problem with its line and id, e.g. "Zeile 4: broken: …". */
    public static function text(FactProblem $problem): string
    {
        $message = self::message($problem);
        if ($problem->factId !== null) {
            /* translators: 1: fact id, 2: what is wrong with the fact */
            $message = sprintf(__('%1$s: %2$s', 'cms-provenance'), $problem->factId, $message);
        }
        if ($problem->line !== null) {
            /* translators: 1: line number in the facts text field, 2: the problem */
            $message = sprintf(__('Line %1$d: %2$s', 'cms-provenance'), $problem->line, $message);
        }

        return $message;
    }

    /**
     * @param list<FactProblem> $problems
     * @return list<string>
     */
    public static function texts(array $problems): array
    {
        return array_map([self::class, 'text'], $problems);
    }

    /** The problem alone, without line and id. Unknown codes fall back to English. */
    public static function message(FactProblem $problem): string
    {
        return match ($problem->code) {
            FactProblem::INVALID_ID => __('id must consist of letters, digits, "-" and "_"', 'cms-provenance'),
            FactProblem::MISSING_TEXT => __('the quoted text is missing', 'cms-provenance'),
            FactProblem::INVALID_SUBJECT => __('subject must be an absolute URI', 'cms-provenance'),
            FactProblem::INVALID_PREDICATE => __('predicate must be a URI or a schema.org term', 'cms-provenance'),
            FactProblem::INVALID_OBJECT_URI => __('an object URI must be absolute', 'cms-provenance'),
            FactProblem::MISSING_OBJECT => __('object is missing', 'cms-provenance'),
            FactProblem::INVALID_EVIDENCE => __('evidence must be an absolute URI', 'cms-provenance'),
            FactProblem::INVALID_CONFIDENCE => __('confidence must be measured, estimated or asserted', 'cms-provenance'),
            /* translators: %s: field name, validFrom or validUntil */
            FactProblem::INVALID_DATE => sprintf(__('%s must be a date (YYYY-MM-DD) or an RFC 3339 date-time', 'cms-provenance'), ...$problem->values),
            /* translators: %d: the number of fields a line may have */
            FactProblem::TOO_MANY_FIELDS => sprintf(__('more than %d fields (a "|" in the quoted words?)', 'cms-provenance'), ...$problem->values),
            /* translators: %s: fact id */
            FactProblem::DUPLICATE_ID => sprintf(__('%s is used twice', 'cms-provenance'), ...$problem->values),
            default => $problem->message(),
        };
    }
}
