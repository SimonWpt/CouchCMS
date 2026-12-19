<?php

declare(strict_types=1);

namespace CouchCMS\Domain;

final class FieldDefinition
{
    public ?string $storageExtension {
        get => $this->type->extractedExtension();
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        public readonly string $name,
        public readonly FieldType $type,
        public readonly string $label = '',
        public readonly string $searchType = 'text',
        public readonly int $order = 0,
        public readonly bool $required = false,
        public readonly array $options = [],
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawType = is_string($data['type'] ?? null) ? strtolower($data['type']) : 'text';
        $fieldType = FieldType::tryFrom($rawType) ?? FieldType::Text;

        $rawOptions = $data['options'] ?? [];
        $options = [];
        if (is_array($rawOptions)) {
            foreach ($rawOptions as $k => $v) {
                $options[(string) $k] = $v;
            }
        }

        return new self(
            name: is_string($data['name'] ?? null) ? $data['name'] : '',
            type: $fieldType,
            label: is_string($data['label'] ?? null) ? $data['label'] : '',
            searchType: is_string($data['search_type'] ?? null) ? $data['search_type'] : 'text',
            order: is_numeric($data['order'] ?? null) ? (int) $data['order'] : 0,
            required: (bool) ($data['required'] ?? false),
            options: $options,
        );
    }

    /**
     * @return array{name: string, type: string, label: string, search_type: string, order: int, required: bool, options: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type->value,
            'label' => $this->label,
            'search_type' => $this->searchType,
            'order' => $this->order,
            'required' => $this->required,
            'options' => $this->options,
        ];
    }
}
