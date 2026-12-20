<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Compaction;

use Rasuvaeff\JsonLd\Context\ActiveContext;
use Rasuvaeff\JsonLd\Keywords;

/**
 * The inverse context, JSON-LD 1.1 API section 4.3: IRI → container →
 * `@language`/`@type`/`@any` → value → term, used to pick the best term
 * for an IRI and a value.
 *
 * @internal
 */
final readonly class InverseContext
{
    public const string ANY = '@any';

    public const string NULL = '@null';

    /**
     * @param array<string, array<string, array{'@language': array<string, string>, '@type': array<string, string>, '@any': array<string, string>}>> $entries
     */
    private function __construct(private array $entries) {}

    public static function of(ActiveContext $context): self
    {
        $defaultLanguage = $context->language !== null ? strtolower($context->language) : Keywords::NONE;
        $terms = array_keys($context->terms);
        usort($terms, static fn(string $a, string $b): int => [strlen($a), $a] <=> [strlen($b), $b]);
        $entries = [];

        foreach ($terms as $term) {
            $definition = $context->terms[$term];

            if ($definition->iri === null) {
                continue;
            }

            $container = $definition->container === [] ? Keywords::NONE : implode('', $definition->container);
            $iri = $definition->iri;
            $entries[$iri][$container] ??= [
                Keywords::LANGUAGE => [],
                Keywords::TYPE => [],
                self::ANY => [Keywords::NONE => $term],
            ];
            $entry = &$entries[$iri][$container];

            if ($definition->reverse) {
                self::claim($entry[Keywords::TYPE], Keywords::REVERSE, $term);
            } elseif ($definition->type === Keywords::NONE) {
                self::claim($entry[Keywords::LANGUAGE], self::ANY, $term);
                self::claim($entry[Keywords::TYPE], self::ANY, $term);
            } elseif ($definition->type !== null) {
                self::claim($entry[Keywords::TYPE], $definition->type, $term);
            } elseif ($definition->hasLanguage || $definition->hasDirection) {
                self::claim($entry[Keywords::LANGUAGE], self::languageKey($definition->hasLanguage, $definition->language, $definition->hasDirection, $definition->direction), $term);
            } elseif ($context->direction !== null) {
                self::claim($entry[Keywords::LANGUAGE], strtolower(($context->language ?? '') . '_' . $context->direction), $term);
                self::claim($entry[Keywords::LANGUAGE], Keywords::NONE, $term);
                self::claim($entry[Keywords::TYPE], Keywords::NONE, $term);
            } else {
                self::claim($entry[Keywords::LANGUAGE], $defaultLanguage, $term);
                self::claim($entry[Keywords::LANGUAGE], Keywords::NONE, $term);
                self::claim($entry[Keywords::TYPE], Keywords::NONE, $term);
            }

            unset($entry);
        }

        return new self($entries);
    }

    public function has(string $iri): bool
    {
        return isset($this->entries[$iri]);
    }

    /**
     * Term Selection, JSON-LD 1.1 API section 4.4.
     *
     * @param list<string> $containers
     * @param '@language'|'@type'|'@any' $typeLanguage
     * @param list<string> $preferredValues
     */
    public function select(string $iri, array $containers, string $typeLanguage, array $preferredValues): ?string
    {
        $containerMap = $this->entries[$iri] ?? [];

        foreach ($containers as $container) {
            if (!isset($containerMap[$container])) {
                continue;
            }

            $map = $containerMap[$container][$typeLanguage];

            foreach ($preferredValues as $item) {
                if (isset($map[$item])) {
                    return $map[$item];
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $map
     */
    private static function claim(array &$map, string $key, string $term): void
    {
        if (!array_key_exists($key, $map)) {
            $map[$key] = $term;
        }
    }

    private static function languageKey(bool $hasLanguage, ?string $language, bool $hasDirection, ?string $direction): string
    {
        if (!$hasDirection) {
            return $language !== null ? strtolower($language) : self::NULL;
        }

        if (!$hasLanguage) {
            return $direction !== null ? '_' . $direction : Keywords::NONE;
        }

        if ($language !== null && $direction !== null) {
            return strtolower($language . '_' . $direction);
        }

        if ($language !== null) {
            return strtolower($language);
        }

        return $direction !== null ? '_' . $direction : self::NULL;
    }
}
