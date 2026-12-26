<?php

namespace XLaravel\Embedding\Driver\Oracle;

use InvalidArgumentException;

enum OracleVectorFormat: string
{
    case Float32 = 'FLOAT32';
    case Int8 = 'INT8';

    public static function fromConfig(): self
    {
        $format = (string) config('embedding-oracle-driver.format', self::Float32->value);

        return self::tryFrom(strtoupper($format))
            ?? throw new InvalidArgumentException("Unsupported Oracle vector format [{$format}].");
    }

    /**
     * Serialize a vector for TO_VECTOR(). INT8 values are scaled to the
     * -127..127 range, which keeps the direction cosine similarity compares.
     *
     * @param  array<int, float|int>  $vector
     */
    public function serialize(array $vector): string
    {
        if ($this === self::Int8) {
            $vector = $this->scale($vector);
        }

        return '['.implode(',', $vector).']';
    }

    /**
     * @param  array<int, float|int>  $vector
     * @return array<int, int>
     */
    private function scale(array $vector): array
    {
        $max = max(array_map('abs', $vector ?: [0]));

        if ($max == 0) {
            return array_map('intval', $vector);
        }

        return array_map(fn ($value) => (int) round($value / $max * 127), $vector);
    }
}
