<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\Facts;

/**
 * One problem with an entered Fact, as a code plus values instead of a
 * finished sentence, so that the WordPress layer can translate it
 * (WordPress\FactMessages). message() and __toString() give the English text
 * for logs and the command line. Framework-free.
 */
final class FactProblem
{
    public const INVALID_ID = 'invalid_id';
    public const MISSING_TEXT = 'missing_text';
    public const INVALID_SUBJECT = 'invalid_subject';
    public const INVALID_PREDICATE = 'invalid_predicate';
    public const INVALID_OBJECT_URI = 'invalid_object_uri';
    public const MISSING_OBJECT = 'missing_object';
    public const INVALID_EVIDENCE = 'invalid_evidence';
    public const INVALID_CONFIDENCE = 'invalid_confidence';
    /** values: the field name, validFrom or validUntil */
    public const INVALID_DATE = 'invalid_date';
    /** values: the number of fields a line may have */
    public const TOO_MANY_FIELDS = 'too_many_fields';
    /** values: the id; the text form names it twice */
    public const DUPLICATE_ID = 'duplicate_id';

    private const MESSAGES = [
        self::INVALID_ID => 'id must consist of letters, digits, "-" and "_"',
        self::MISSING_TEXT => 'the quoted text is missing',
        self::INVALID_SUBJECT => 'subject must be an absolute URI',
        self::INVALID_PREDICATE => 'predicate must be a URI or a schema.org term',
        self::INVALID_OBJECT_URI => 'an object URI must be absolute',
        self::MISSING_OBJECT => 'object is missing',
        self::INVALID_EVIDENCE => 'evidence must be an absolute URI',
        self::INVALID_CONFIDENCE => 'confidence must be measured, estimated or asserted',
        self::INVALID_DATE => '%s must be a date (YYYY-MM-DD) or an RFC 3339 date-time',
        self::TOO_MANY_FIELDS => 'more than %d fields (a "|" in the quoted words?)',
        self::DUPLICATE_ID => '%s is used twice',
    ];

    /**
     * @param list<string|int> $values filled into the message, see the constants
     * @param string|null      $factId the id as entered, when the problem is not the id itself
     * @param int|null         $line   the line of the text form (1-based)
     */
    public function __construct(
        public readonly string $code,
        public readonly array $values = [],
        public readonly ?string $factId = null,
        public readonly ?int $line = null,
    ) {
    }

    public function onLine(int $line): self
    {
        return new self($this->code, $this->values, $this->factId, $line);
    }

    /** The English message, without the id and line. */
    public function message(): string
    {
        return vsprintf(self::MESSAGES[$this->code] ?? $this->code, $this->values);
    }

    /** The English message with the line and id, e.g. "Line 4: broken: subject must be an absolute URI". */
    public function __toString(): string
    {
        $message = ($this->factId !== null ? $this->factId . ': ' : '') . $this->message();

        return $this->line !== null ? sprintf('Line %d: %s', $this->line, $message) : $message;
    }
}
