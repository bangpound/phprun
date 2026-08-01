<?php

declare(strict_types=1);

namespace Phprun;

use JsonException;
use Phprun\Exception\PhprunException;
use stdClass;

/**
 * The inline Composer metadata block of a phprun script.
 *
 * The block is literal composer.json, so anything Composer understands works.
 * Manifests are content-addressed: semantically identical blocks must hash
 * identically so they share one vendor tree.
 */
final class Manifest
{
    public const BLOCK_OPEN = '// /// composer';
    public const BLOCK_CLOSE = '// ///';

    /**
     * @param array<string, mixed> $data  Associative form — hashing only.
     *                                    Empty objects appear here as [], exactly
     *                                    as the original script saw them, which is
     *                                    what keeps existing cache keys valid.
     * @param stdClass             $shape Object form — serialization only.
     *                                    Preserves {} vs [] at every depth.
     */
    private function __construct(
        private readonly array $data,
        private readonly stdClass $shape,
    ) {
    }

    /**
     * Parse the metadata block out of a script's source.
     *
     * @return self|null Null when the script declares no dependencies.
     *
     * @throws PhprunException When the block is present but malformed.
     */
    public static function fromSource(string $source): ?self
    {
        $block = self::extractBlock($source);

        if ($block === null) {
            return null;
        }

        try {
            // Decoded twice on purpose: as an object first, because an empty
            // JSON object and an empty JSON array both decode to [] in
            // associative mode and there is no way to tell them apart after.
            $shape = json_decode($block, false, 512, JSON_THROW_ON_ERROR);

            if (!$shape instanceof stdClass) {
                throw new PhprunException('metadata block must be a JSON object');
            }

            /** @var array<string, mixed> $data */
            $data = json_decode($block, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new PhprunException('metadata block is not valid JSON: ' . $e->getMessage());
        }

        return new self($data, $shape);
    }

    /**
     * Content address for this manifest under a given PHP version.
     *
     * The PHP version is part of the key because a vendor tree resolved for
     * one PHP minor is not necessarily valid for another.
     *
     * @param string $phpVersion MAJOR.MINOR, e.g. "8.5".
     */
    public function cacheKey(string $phpVersion): string
    {
        $canonical = json_encode(self::canonicalize($this->data), JSON_THROW_ON_ERROR);

        return hash('sha256', $canonical . '|php' . $phpVersion);
    }

    /**
     * This manifest as the composer.json to write into an environment.
     */
    public function toJson(): string
    {
        $json = json_encode(
            $this->shape,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return $json . "\n";
    }

    /**
     * @throws PhprunException
     */
    private static function extractBlock(string $source): ?string
    {
        $lines = preg_split('/\R/', $source, -1, PREG_SPLIT_NO_EMPTY);

        if ($lines === false) {
            return null;
        }

        $inside = false;
        $buffer = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if (!$inside) {
                if ($trimmed === self::BLOCK_OPEN) {
                    $inside = true;
                }

                continue;
            }

            if ($trimmed === self::BLOCK_CLOSE) {
                return implode("\n", $buffer);
            }

            if (!str_starts_with($trimmed, '//')) {
                throw new PhprunException('metadata block contains a non-comment line: ' . $trimmed);
            }

            $buffer[] = (string) preg_replace('/^\/\/ ?/', '', $trimmed);
        }

        if ($inside) {
            throw new PhprunException(
                'metadata block was opened but never closed with "' . self::BLOCK_CLOSE . '"',
            );
        }

        return null;
    }

    /**
     * Recursively sort object keys so semantically identical blocks hash
     * identically. Lists keep their order — it is meaningful to Composer.
     */
    private static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonicalize(...), $value);

        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
