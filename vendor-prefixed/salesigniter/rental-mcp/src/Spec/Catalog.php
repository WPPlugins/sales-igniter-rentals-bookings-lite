<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Spec;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Support\Json;

/**
 * The tool contract: every spec in spec/tools/, in a fixed order (name order, so `tools/list` is deterministic).
 */
final class Catalog
{
    /** @var array<string, ToolSpec> */
    private array $tools = [];

    /**
     * @param iterable<ToolSpec> $tools
     */
    public function __construct(iterable $tools = [])
    {
        foreach ($tools as $tool) {
            $this->tools[$tool->name] = $tool;
        }
        ksort($this->tools, SORT_STRING);
    }

    /**
     * The package's own contract.
     */
    public static function default(): self
    {
        static $cache = null;
        if ($cache instanceof self) {
            return $cache;
        }
        return $cache = self::fromDirectory(dirname(__DIR__, 2) . '/spec/tools');
    }

    public static function fromDirectory(string $dir): self
    {
        $files = glob(rtrim($dir, '/') . '/*.json');
        if ($files === false || $files === []) {
            throw new \RuntimeException('No tool specs in ' . $dir);
        }
        sort($files, SORT_STRING);
        $tools = [];
        foreach ($files as $file) {
            $raw = file_get_contents($file);
            $data = is_string($raw) ? Json::decode($raw) : null;
            if (!is_array($data)) {
                throw new \RuntimeException('Unreadable tool spec ' . $file);
            }
            /** @var array<string, mixed> $data */
            $tools[] = ToolSpec::fromArray($data);
        }
        return new self($tools);
    }

    public function get(string $name): ?ToolSpec
    {
        return $this->tools[$name] ?? null;
    }

    /** @return list<ToolSpec> */
    public function all(): array
    {
        return array_values($this->tools);
    }

    /** @return list<ToolSpec> */
    public function forAudience(string $audience): array
    {
        return array_values(array_filter($this->tools, static fn (ToolSpec $t): bool => $t->audience === $audience));
    }

    /**
     * @param list<string> $names
     */
    public function only(array $names): self
    {
        return new self(array_filter($this->tools, static fn (ToolSpec $t): bool => in_array($t->name, $names, true)));
    }

    public function with(ToolSpec $tool): self
    {
        $tools = $this->tools;
        $tools[$tool->name] = $tool;
        return new self($tools);
    }
}
