<?php

namespace SemanticPrototype;

/**
 * Embeddings are stored normalized as little-endian float32, so the cosine similarity is a dot product.
 */
final class Vectors
{
    /**
     * @param  list<float>  $vector
     * @return list<float>
     */
    public static function normalize(array $vector): array
    {
        $length = sqrt(array_sum(array_map(fn (float $value) => $value * $value, $vector)));

        return $length > 0.0 ? array_map(fn (float $value) => $value / $length, $vector) : $vector;
    }

    /**
     * @param  list<float>  $vector
     */
    public static function pack(array $vector): string
    {
        return pack('g*', ...$vector);
    }

    /**
     * @return list<float>
     */
    public static function unpack(string $blob): array
    {
        $values = unpack('g*', $blob);

        return $values === false ? [] : array_values(array_map(fn (mixed $value) => (float) $value, $values));
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function dot(array $a, array $b): float
    {
        if (count($a) !== count($b)) {
            throw new \InvalidArgumentException('Vectors of different dimensions ('.count($a).' and '.count($b).').');
        }
        $sum = 0.0;
        foreach ($a as $i => $value) {
            $sum += $value * $b[$i];
        }

        return $sum;
    }
}
