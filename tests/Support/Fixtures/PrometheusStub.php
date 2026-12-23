<?php

declare(strict_types=1);

/*
 * Stands in for promphp/prometheus_client_php, which this package does not depend
 * on, so that the adapter in docs/guides/operations.md can run. It copies only the
 * signatures the example uses.
 */

namespace Prometheus\Storage {
    final class Redis
    {
        /** @param  array<string, mixed>  $options */
        public function __construct(public array $options = []) {}
    }
}

namespace Prometheus {
    final class Metric
    {
        /** @var list<array{string, float, list<string>}> */
        public array $calls = [];

        /** @param  list<string>  $labels */
        public function incBy(float $by, array $labels = []): void
        {
            $this->calls[] = ['incBy', $by, $labels];
        }

        /** @param  list<string>  $labels */
        public function set(float $value, array $labels = []): void
        {
            $this->calls[] = ['set', $value, $labels];
        }

        /** @param  list<string>  $labels */
        public function observe(float $value, array $labels = []): void
        {
            $this->calls[] = ['observe', $value, $labels];
        }
    }

    final class CollectorRegistry
    {
        /** @var array<string, Metric> */
        public array $metrics = [];

        public function __construct(public object $storage) {}

        /** @param  list<string>  $labels */
        public function getOrRegisterCounter(string $namespace, string $name, string $help, array $labels = []): Metric
        {
            return $this->metrics[$name] ??= new Metric;
        }

        /** @param  list<string>  $labels */
        public function getOrRegisterGauge(string $namespace, string $name, string $help, array $labels = []): Metric
        {
            return $this->metrics[$name] ??= new Metric;
        }

        /** @param  list<string>  $labels */
        public function getOrRegisterHistogram(string $namespace, string $name, string $help, array $labels = []): Metric
        {
            return $this->metrics[$name] ??= new Metric;
        }
    }
}
