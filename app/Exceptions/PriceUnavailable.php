<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A delivery cannot be priced because something it is priced from could not be verified: the
 * address is not on the map, or the driving distance could not be had. It is never priced at
 * $0 and its distance band is never guessed; this says what is missing instead.
 */
class PriceUnavailable extends RuntimeException
{
    /**
     * @param  list<string>  $missing  what could not be verified, each as a short phrase
     */
    public function __construct(public readonly array $missing)
    {
        parent::__construct('The delivery cannot be priced yet: '.implode('; ', $missing).'.');
    }
}
