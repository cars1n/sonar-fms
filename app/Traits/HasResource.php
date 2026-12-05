<?php

namespace App\Traits;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use LogicException;

trait HasResource
{
    /**
     * Resolve the model's Laravel API resource, including for an empty collection.
     */
    public static function resource($value): JsonResource
    {
        foreach (static::guessResourceName() as $resource) {
            if (class_exists($resource)) {
                return $value instanceof Collection
                    ? $resource::collection($value)
                    : $resource::make($value);
            }
        }

        throw new LogicException('No API resource found for '.static::class);
    }
}
