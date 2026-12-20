<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Compaction;

use Rasuvaeff\JsonLd\Context\ActiveContext;
use Rasuvaeff\JsonLd\Context\Syntax;
use Rasuvaeff\JsonLd\Exception\ErrorCode;
use Rasuvaeff\JsonLd\Exception\InvalidContextException;
use Rasuvaeff\JsonLd\Keywords;

/**
 * IRI Compaction, JSON-LD 1.1 API section 6.2: picks a term, a compact
 * IRI, a vocabulary-relative or a document-relative form for an IRI.
 * Inverse contexts are built once per active context.
 *
 * @internal
 *
 * @psalm-import-type JsonValue from \Rasuvaeff\JsonLd\Json
 */
final class IriCompactor
{
    /** @var \WeakMap<ActiveContext, InverseContext> */
    private \WeakMap $inverse;

    /**
     * @param bool $relative document-relative IRIs are made relative to the base IRI of the active context
     */
    public function __construct(private readonly bool $relative = true)
    {
        /** @var \WeakMap<ActiveContext, InverseContext> $inverse */
        $inverse = new \WeakMap();
        $this->inverse = $inverse;
    }

    public function inverse(ActiveContext $context): InverseContext
    {
        $cached = $this->inverse[$context] ?? null;

        if (!$cached instanceof InverseContext) {
            $cached = InverseContext::of($context);
            $this->inverse[$context] = $cached;
        }

        return $cached;
    }

    /**
     * @throws InvalidContextException when an absolute IRI would read as a compact IRI
     */
    public function compact(ActiveContext $context, string $iri, mixed $value = null, bool $vocab = false, bool $reverse = false): string
    {
        $inverse = $this->inverse($context);

        if ($vocab && $inverse->has($iri)) {
            $term = $this->selectTerm($context, $inverse, $iri, $value, $reverse);

            if ($term !== null) {
                return $term;
            }
        }

        if (Keywords::isKeyword($iri)) {
            return $iri;
        }

        if ($vocab && $context->vocab !== null && str_starts_with($iri, $context->vocab)
            && strlen($iri) > strlen($context->vocab)
        ) {
            $suffix = substr($iri, strlen($context->vocab));

            if (!$context->term($suffix) instanceof \Rasuvaeff\JsonLd\Context\TermDefinition) {
                return $suffix;
            }
        }

        $compactIri = null;

        foreach ($context->terms as $term => $definition) {
            $prefixIri = $definition->iri;

            if (in_array($prefixIri, [null, $iri, ''], strict: true) || !$definition->prefix
                || !str_starts_with($iri, $prefixIri)
            ) {
                continue;
            }

            $candidate = $term . ':' . substr($iri, strlen($prefixIri));

            if (($compactIri === null || strlen($candidate) < strlen($compactIri)
                || (strlen($candidate) === strlen($compactIri) && strcmp($candidate, $compactIri) < 0))
                && (!$context->term($candidate) instanceof \Rasuvaeff\JsonLd\Context\TermDefinition || ($context->term($candidate)?->iri === $iri && $value === null))
            ) {
                $compactIri = $candidate;
            }
        }

        if ($compactIri !== null) {
            return $compactIri;
        }

        $colon = strpos($iri, ':');

        if ($colon !== false && $colon > 0) {
            $scheme = substr($iri, 0, $colon);

            if (($context->term($scheme)->prefix ?? false) && !str_starts_with(substr($iri, $colon + 1), '//')) {
                throw new InvalidContextException(ErrorCode::IriConfusedWithPrefix, sprintf('IRI confused with prefix: "%s"', $iri));
            }
        }

        if (!$vocab && $this->relative && $context->base !== null && !Syntax::isBlankNode($iri)) {
            return RelativeIri::of($iri, $context->base);
        }

        return $iri;
    }

    private function selectTerm(ActiveContext $context, InverseContext $inverse, string $iri, mixed $value, bool $reverse): ?string
    {
        $map = is_array($value) && !array_is_list($value) ? $value : null;
        $defaultLanguage = match (true) {
            $context->direction !== null => strtolower(($context->language ?? '') . '_' . $context->direction),
            $context->language !== null => strtolower($context->language),
            default => Keywords::NONE,
        };
        $containers = [];
        $typeLanguage = Keywords::LANGUAGE;
        $typeLanguageValue = InverseContext::NULL;
        $isGraph = $map !== null && Values::isGraphObject($map);

        if ($map !== null && array_key_exists(Keywords::INDEX, $map) && !$isGraph) {
            array_push($containers, Keywords::INDEX, Keywords::INDEX . Keywords::SET);
        }

        if ($reverse) {
            $typeLanguage = Keywords::TYPE;
            $typeLanguageValue = Keywords::REVERSE;
            $containers[] = Keywords::SET;
        } elseif ($map !== null && array_key_exists(Keywords::LIST, $map)) {
            if (!array_key_exists(Keywords::INDEX, $map)) {
                $containers[] = Keywords::LIST;
            }

            $list = is_array($map[Keywords::LIST]) ? $map[Keywords::LIST] : [];
            $commonType = null;
            $commonLanguage = $list === [] ? $defaultLanguage : null;

            /** @var JsonValue $item */
            foreach ($list as $item) {
                $itemLanguage = Keywords::NONE;
                $itemType = Keywords::NONE;
                $isValue = is_array($item) && array_key_exists(Keywords::VALUE, $item);

                if ($isValue) {
                    if (array_key_exists(Keywords::DIRECTION, $item)) {
                        $itemLanguage = strtolower(self::str($item[Keywords::LANGUAGE] ?? '') . '_' . self::str($item[Keywords::DIRECTION]));
                    } elseif (array_key_exists(Keywords::LANGUAGE, $item)) {
                        $itemLanguage = strtolower(self::str($item[Keywords::LANGUAGE]));
                    } elseif (array_key_exists(Keywords::TYPE, $item)) {
                        $itemType = self::str($item[Keywords::TYPE]);
                    } else {
                        $itemLanguage = InverseContext::NULL;
                    }
                } else {
                    $itemType = Keywords::ID;
                }

                if ($commonLanguage === null) {
                    $commonLanguage = $itemLanguage;
                } elseif ($itemLanguage !== $commonLanguage && $isValue) {
                    $commonLanguage = Keywords::NONE;
                }

                if ($commonType === null) {
                    $commonType = $itemType;
                } elseif ($itemType !== $commonType) {
                    $commonType = Keywords::NONE;
                }

                if ($commonLanguage === Keywords::NONE && $commonType === Keywords::NONE) {
                    break;
                }
            }

            $commonLanguage ??= Keywords::NONE;
            $commonType ??= Keywords::NONE;

            if ($commonType !== Keywords::NONE) {
                $typeLanguage = Keywords::TYPE;
                $typeLanguageValue = $commonType;
            } else {
                $typeLanguageValue = $commonLanguage;
            }
        } elseif ($isGraph) {
            if (array_key_exists(Keywords::INDEX, $map)) {
                array_push($containers, '@graph@index', '@graph@index@set');
            }

            if (array_key_exists(Keywords::ID, $map)) {
                array_push($containers, '@graph@id', '@graph@id@set');
            }

            array_push($containers, Keywords::GRAPH, '@graph@set', Keywords::SET);

            if (!array_key_exists(Keywords::INDEX, $map)) {
                array_push($containers, '@graph@index', '@graph@index@set');
            }

            if (!array_key_exists(Keywords::ID, $map)) {
                array_push($containers, '@graph@id', '@graph@id@set');
            }

            array_push($containers, Keywords::INDEX, '@index@set');
            $typeLanguage = Keywords::TYPE;
            $typeLanguageValue = Keywords::ID;
        } else {
            if ($map !== null && array_key_exists(Keywords::VALUE, $map)) {
                if (array_key_exists(Keywords::DIRECTION, $map) && !array_key_exists(Keywords::INDEX, $map)) {
                    $typeLanguageValue = strtolower(self::str($map[Keywords::LANGUAGE] ?? '') . '_' . self::str($map[Keywords::DIRECTION]));
                    array_push($containers, Keywords::LANGUAGE, '@language@set');
                } elseif (array_key_exists(Keywords::LANGUAGE, $map) && !array_key_exists(Keywords::INDEX, $map)) {
                    $typeLanguageValue = strtolower(self::str($map[Keywords::LANGUAGE]));
                    array_push($containers, Keywords::LANGUAGE, '@language@set');
                } elseif (array_key_exists(Keywords::TYPE, $map)) {
                    $typeLanguage = Keywords::TYPE;
                    $typeLanguageValue = self::str($map[Keywords::TYPE]);
                }
            } else {
                $typeLanguage = Keywords::TYPE;
                $typeLanguageValue = Keywords::ID;
                array_push($containers, Keywords::ID, '@id@set', Keywords::TYPE, '@set@type');
            }

            $containers[] = Keywords::SET;
        }

        $containers[] = Keywords::NONE;

        if ($map === null || !array_key_exists(Keywords::INDEX, $map)) {
            array_push($containers, Keywords::INDEX, '@index@set');
        }

        if ($map !== null && count($map) === 1 && array_key_exists(Keywords::VALUE, $map)) {
            array_push($containers, Keywords::LANGUAGE, '@language@set');
        }

        $preferred = [];

        if ($typeLanguageValue === Keywords::REVERSE) {
            $preferred[] = Keywords::REVERSE;
        }

        /** @var JsonValue $id */
        $id = $map !== null ? ($map[Keywords::ID] ?? null) : null;

        if (($typeLanguageValue === Keywords::ID || $typeLanguageValue === Keywords::REVERSE) && is_string($id)) {
            $compactedId = $this->compact($context, $id, vocab: true);

            if ($context->term($compactedId)?->iri === $id) {
                array_push($preferred, Keywords::VOCAB, Keywords::ID, Keywords::NONE);
            } else {
                array_push($preferred, Keywords::ID, Keywords::VOCAB, Keywords::NONE);
            }
        } else {
            array_push($preferred, $typeLanguageValue, Keywords::NONE);

            if ($map !== null && array_key_exists(Keywords::LIST, $map) && $map[Keywords::LIST] === []) {
                $typeLanguage = InverseContext::ANY;
            }
        }

        $preferred[] = InverseContext::ANY;

        foreach ($preferred as $item) {
            $underscore = strpos($item, '_');

            if ($underscore !== false) {
                $preferred[] = substr($item, $underscore);
            }
        }

        return $inverse->select($iri, $containers, $typeLanguage, $preferred);
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
