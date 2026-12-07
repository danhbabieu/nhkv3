<?php
declare(strict_types=1);

namespace NHK\Core\Application\Dictionary;

use NHK\Core\Domain\Dictionary\DictionaryLanguageTag;

use NHK\Core\Application\Semantic\StructuredSemanticInterpreter;

/** Admission for one Capture-owned lexical command, before Capture side effects. */
final class DictionaryEditorialAdmission
{
    public const RESOLUTION_CONTEXT_FIELDS = ['locale', 'lexical_locale', 'domain', 'usage_scope', 'region', 'community', 'scope', 'term_type'];
    public const AUTHORING_CONTEXT_FIELDS = [...self::RESOLUTION_CONTEXT_FIELDS, 'usage_note', 'usage_notes'];

    private const CAPABILITY = 'nhk_curate_dictionary';
    private const CAPTURE_FIELDS = ['idempotency_key', 'documentation_checkpoint', 'purpose', 'intent', 'text', 'dictionary_owner_plan'];
    private const COMMAND_FIELDS = ['operation', 'term', 'preferred_form', 'form', 'definition', 'enrichment_field', 'context'];

    public static function isRequest(array $input): bool
    {
        return is_array($input['dictionary_owner_plan'] ?? null) && $input['dictionary_owner_plan'] !== [];
    }

    public static function isUntypedNaturalCommand(array $input): bool
    {
        if (self::isRequest($input)) return false;
        $text = trim((string) ($input['text'] ?? ''));
        return $text !== '' && (new StructuredSemanticInterpreter())->dictionaryOwnerCommand($text) !== null;
    }

    public static function activated(): bool
    {
        $configured = defined('NHK_DICTIONARY_EDITORIAL_ENABLED')
            ? constant('NHK_DICTIONARY_EDITORIAL_ENABLED')
            : (getenv('NHK_DICTIONARY_EDITORIAL_ENABLED') ?: '');
        return in_array(strtolower(trim((string) $configured)), ['1', 'true', 'yes', 'on'], true);
    }

    /** @param callable(string):bool $can */
    public static function mayPersistObservation(string $environment, bool $activated, callable $can): bool
    {
        if (!in_array(strtolower(trim($environment)), ['production', 'prod'], true)) return true;
        return $activated && (bool) $can(self::CAPABILITY);
    }

    /** @param callable(string):bool $can @return array{allowed:bool,code:?string} */
    public static function decision(array $input, string $environment, bool $activated, callable $can): array
    {
        if (self::shapeCode($input) !== null) return ['allowed' => false, 'code' => 'DICTIONARY_EDITORIAL_SCOPE_INVALID'];
        if (strtolower(trim($environment)) === 'staging') return ['allowed' => false, 'code' => 'DICTIONARY_STAGING_SCOPE_REQUIRED'];
        if (in_array(strtolower(trim($environment)), ['production', 'prod'], true) && !$activated) return ['allowed' => false, 'code' => 'DICTIONARY_EDITORIAL_NOT_ENABLED'];
        if (!(bool) $can(self::CAPABILITY)) return ['allowed' => false, 'code' => 'DICTIONARY_EDITORIAL_CAPABILITY_REQUIRED'];
        return ['allowed' => true, 'code' => null];
    }

    public static function shapeCode(array $input): ?string
    {
        return !self::isRequest($input) || self::invalidShape($input) ? 'DICTIONARY_EDITORIAL_SCOPE_INVALID' : null;
    }

    private static function invalidShape(array $input): bool
    {
        if (array_diff(array_keys($input), self::CAPTURE_FIELDS) !== []) return true;
        if (strtoupper(trim((string) ($input['purpose'] ?? ''))) !== 'EDITORIAL') return true;
        if (strtoupper(trim((string) ($input['intent'] ?? ''))) !== 'KNOWLEDGE_DELTA') return true;
        $command = $input['dictionary_owner_plan'];
        if (array_diff(array_keys($command), self::COMMAND_FIELDS) !== []) return true;
        foreach (['operation' => 32, 'term' => 255, 'preferred_form' => 255, 'form' => 255, 'definition' => 4000, 'enrichment_field' => 32] as $field => $max) {
            if (array_key_exists($field, $command) && (!is_string($command[$field]) || mb_strlen($command[$field]) > $max)) return true;
        }
        if (!is_string($input['text'] ?? null) || trim($input['text']) === '' || mb_strlen($input['text']) > 20000) return true;
        if (isset($command['enrichment_field']) && !in_array($command['enrichment_field'], ['definition_refinement', 'usage_note', 'lexical_context'], true)) return true;
        $operation = strtoupper(trim((string) ($command['operation'] ?? '')));
        if (!in_array($operation, ['CREATE', 'ADD_FORM', 'ADD_SENSE', 'ENRICH'], true)) return true;
        $term = trim((string) ($command['term'] ?? $command['preferred_form'] ?? ''));
        if ($term === '') return true;
        if ($operation === 'ADD_FORM' && trim((string) ($command['form'] ?? '')) === '') return true;
        if (in_array($operation, ['CREATE', 'ADD_SENSE', 'ENRICH'], true) && trim((string) ($command['definition'] ?? '')) === '') return true;
        if (!array_key_exists('context', $command)) return false;
        if (!is_array($command['context'])) return true;
        foreach ($command['context'] as $field => $value) {
            if (!in_array($field, self::AUTHORING_CONTEXT_FIELDS, true)) return true;
            if (in_array($field, ['locale', 'lexical_locale'], true)
                && (!is_string($value) || DictionaryLanguageTag::canonicalize($value) === null)) return true;
            if (is_string($value) && trim($value) !== '' && mb_strlen($value) <= 1000 && $field !== 'usage_notes') continue;
            if (!in_array($field, ['usage_scope', 'usage_notes'], true) || !is_array($value) || !array_is_list($value) || $value === [] || count($value) > 20) return true;
            foreach ($value as $item) {
                if (!is_string($item) || trim($item) === '' || mb_strlen($item) > 1000) return true;
            }
        }
        return false;
    }
}
