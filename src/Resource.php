<?php
declare(strict_types=1);

namespace Ringwillow;

/** A group of API calls: $rw->calls->list(['limit' => 20]). */
final class Resource
{
    /** @param array<string, \Closure> $methods */
    public function __construct(private array $methods)
    {
    }

    public function __call(string $name, array $args): mixed
    {
        if (!isset($this->methods[$name])) {
            throw new \BadMethodCallException("Ringwillow: no method $name");
        }
        return ($this->methods[$name])(...$args);
    }
}
