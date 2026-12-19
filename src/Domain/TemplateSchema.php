<?php

declare(strict_types=1);

namespace CouchCMS\Domain;

final readonly class TemplateSchema
{
    /**
     * Built-in level the template requires; a custom raw level is rounded UP (never less restrictive).
     */
    public AccessLevel $accessLevel;

    /**
     * Raw integer level required to view pages of the template. This is what is persisted and compared.
     */
    public int $requiredLevel;

    /**
     * @param AccessLevel|int $accessLevel level required to view the template (raw integers are kept as is)
     * @param list<FieldDefinition> $fields
     * @param bool $executable false when the template cannot be requested publicly
     * @param string $type legacy template type ('' for regular templates, e.g. 'tile' for mosaic tiles)
     */
    public function __construct(
        public string $name,
        public string $title = '',
        public string $description = '',
        public bool $clonable = false,
        public bool $commentable = false,
        public bool $dynamicFolders = false,
        public bool $nestedPages = false,
        public bool $gallery = false,
        public bool $hasGlobals = false,
        public bool $hidden = false,
        AccessLevel|int $accessLevel = AccessLevel::Anonymous,
        public int $order = 0,
        public array $fields = [],
        public bool $executable = true,
        public string $type = '',
    ) {
        $this->requiredLevel = $accessLevel instanceof AccessLevel ? $accessLevel->value : $accessLevel;
        $this->accessLevel = $accessLevel instanceof AccessLevel ? $accessLevel : AccessLevel::forRequirement($accessLevel);
    }

    /**
     * True when pages of this template may be shown to the public at all (regular, visible, executable).
     */
    public function isPubliclyListable(): bool
    {
        return !$this->hidden && $this->executable && $this->type === '';
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $fields = [];
        if (is_array($data['fields'] ?? null)) {
            foreach ($data['fields'] as $fieldData) {
                if (is_array($fieldData)) {
                    $normalized = [];
                    foreach ($fieldData as $k => $v) {
                        $normalized[(string) $k] = $v;
                    }
                    $fields[] = FieldDefinition::fromArray($normalized);
                }
            }
        }

        return new self(
            name: is_string($data['name'] ?? null) ? $data['name'] : '',
            title: is_string($data['title'] ?? null) ? $data['title'] : '',
            description: is_string($data['description'] ?? null) ? $data['description'] : '',
            clonable: (bool) ($data['clonable'] ?? false),
            commentable: (bool) ($data['commentable'] ?? false),
            dynamicFolders: (bool) ($data['dynamic_folders'] ?? false),
            nestedPages: (bool) ($data['nested_pages'] ?? false),
            gallery: (bool) ($data['gallery'] ?? false),
            hasGlobals: (bool) ($data['has_globals'] ?? false),
            hidden: (bool) ($data['hidden'] ?? false),
            accessLevel: is_numeric($data['access_level'] ?? null) ? (int) $data['access_level'] : 0,
            order: is_numeric($data['order'] ?? null) ? (int) $data['order'] : 0,
            fields: $fields,
            executable: (bool) ($data['executable'] ?? true),
            type: is_string($data['type'] ?? null) ? $data['type'] : '',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'clonable' => $this->clonable,
            'commentable' => $this->commentable,
            'dynamic_folders' => $this->dynamicFolders,
            'nested_pages' => $this->nestedPages,
            'gallery' => $this->gallery,
            'has_globals' => $this->hasGlobals,
            'hidden' => $this->hidden,
            'executable' => $this->executable,
            'type' => $this->type,
            'access_level' => $this->requiredLevel,
            'order' => $this->order,
            'fields' => array_map(
                static fn(FieldDefinition $f): array => $f->toArray(),
                $this->fields,
            ),
        ];
    }

    public function getField(string $name): ?FieldDefinition
    {
        return array_find(
            $this->fields,
            static fn(FieldDefinition $field): bool => $field->name === $name,
        );
    }
}
