<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Spec;

/**
 * One tool of the contract, as read from spec/tools/<name>.json.
 */
final class ToolSpec
{
    public const AUDIENCE_STOREFRONT = 'storefront';
    public const AUDIENCE_STAFF = 'staff';

    /**
     * @param list<string> $scopes
     * @param array<string, mixed> $annotations
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed> $outputSchema
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly string $audience,
        public readonly array $scopes,
        public readonly array $annotations,
        public readonly array $inputSchema,
        public readonly array $outputSchema,
        public readonly int $rateCost = 1,
        public readonly bool $write = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['name', 'title', 'description', 'audience'] as $key) {
            if (!isset($data[$key]) || !is_string($data[$key]) || $data[$key] === '') {
                throw new \InvalidArgumentException('Tool spec is missing "' . $key . '".');
            }
        }
        if (!isset($data['inputSchema']) || !is_array($data['inputSchema']) || !isset($data['outputSchema']) || !is_array($data['outputSchema'])) {
            throw new \InvalidArgumentException('Tool spec "' . $data['name'] . '" needs inputSchema and outputSchema.');
        }
        $extra = isset($data['x-rental-mcp']) && is_array($data['x-rental-mcp']) ? $data['x-rental-mcp'] : [];
        $scopes = [];
        foreach (is_array($data['scopes'] ?? null) ? $data['scopes'] : [] as $scope) {
            if (is_string($scope)) {
                $scopes[] = $scope;
            }
        }
        /** @var array<string, mixed> $annotations */
        $annotations = is_array($data['annotations'] ?? null) ? $data['annotations'] : [];
        /** @var array<string, mixed> $input */
        $input = $data['inputSchema'];
        /** @var array<string, mixed> $output */
        $output = $data['outputSchema'];
        return new self(
            $data['name'],
            $data['title'],
            $data['description'],
            $data['audience'],
            $scopes,
            $annotations,
            $input,
            $output,
            isset($extra['rate_cost']) && is_int($extra['rate_cost']) ? max(1, $extra['rate_cost']) : 1,
            ($extra['write'] ?? false) === true,
        );
    }

    /**
     * The tool as `tools/list` shows it (MCP Tool shape; our internal keys stay out).
     *
     * @return array<string, mixed>
     */
    public function toMcp(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
            'outputSchema' => $this->outputSchema,
            'annotations' => $this->annotations,
        ];
    }

    /**
     * A copy with another description (platforms may add a sentence, e.g. the shop's name).
     */
    public function withDescription(string $description): self
    {
        return new self($this->name, $this->title, $description, $this->audience, $this->scopes, $this->annotations,
            $this->inputSchema, $this->outputSchema, $this->rateCost, $this->write);
    }
}
