<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Exception;

/**
 * Data the algorithms would leave out without a word, reported because
 * {@see \Rasuvaeff\JsonLd\ProcessingOptions::$safe} is on.
 *
 * @api
 */
final class DataLossException extends JsonLdException
{
    /**
     * @param string $reason what would be lost
     * @param string|null $pointer JSON Pointer (RFC 6901) to it in the input document; null when it is found after
     *                             expansion, in the RDF conversion, where positions are gone
     */
    public function __construct(string $reason, public readonly ?string $pointer = null)
    {
        parent::__construct(
            ErrorCode::DataLoss,
            sprintf('data loss: %s%s', $reason, $pointer === null ? '' : sprintf(' at "%s"', $pointer)),
        );
    }
}
