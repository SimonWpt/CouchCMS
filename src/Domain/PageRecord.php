<?php

declare(strict_types=1);

namespace CouchCMS\Domain;

final class PageRecord
{
    public bool $isPublished {
        get => $this->status === PageStatus::Published;
    }

    /**
     * Built-in level the page requires; a custom raw level is rounded UP (never less restrictive).
     */
    public readonly AccessLevel $accessLevel;

    /**
     * Raw integer level required to view the page. This is what is persisted and compared.
     */
    public readonly int $requiredLevel;

    /**
     * @param AccessLevel|int $accessLevel effective level required to view the page (raw integers are kept as is)
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public readonly int $id,
        public readonly string $templateName,
        public readonly string $slug,
        public readonly string $title,
        public readonly PageStatus $status,
        AccessLevel|int $accessLevel,
        public readonly ?string $folderPath = null,
        public readonly ?string $publishDate = null,
        public readonly ?string $modificationDate = null,
        public readonly bool $isMaster = false,
        public readonly int $commentsCount = 0,
        public readonly bool $commentsOpen = true,
        public readonly int $parentId = 0,
        public readonly array $fields = [],
        public readonly array $meta = [],
    ) {
        $this->requiredLevel = $accessLevel instanceof AccessLevel ? $accessLevel->value : $accessLevel;
        $this->accessLevel = $accessLevel instanceof AccessLevel ? $accessLevel : AccessLevel::forRequirement($accessLevel);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawStatus = $data['status'] ?? 'published';
        $status = is_int($rawStatus)
            ? PageStatus::fromLegacyCode($rawStatus)
            : (PageStatus::tryFrom(is_scalar($rawStatus) ? (string) $rawStatus : 'published') ?? PageStatus::Published);

        $rawLevel = $data['access_level'] ?? 0;
        $accessLevel = is_numeric($rawLevel) ? (int) $rawLevel : 0;

        $fields = [];
        if (is_array($data['fields'] ?? null)) {
            foreach ($data['fields'] as $k => $v) {
                $fields[(string) $k] = $v;
            }
        }

        $meta = [];
        if (is_array($data['meta'] ?? null)) {
            foreach ($data['meta'] as $k => $v) {
                $meta[(string) $k] = $v;
            }
        }

        return new self(
            id: is_numeric($data['id'] ?? null) ? (int) $data['id'] : 0,
            templateName: is_string($data['template'] ?? null) ? $data['template'] : '',
            slug: is_string($data['slug'] ?? null) ? $data['slug'] : '',
            title: is_string($data['title'] ?? null) ? $data['title'] : '',
            status: $status,
            accessLevel: $accessLevel,
            folderPath: is_string($data['folder'] ?? null) && $data['folder'] !== '' ? $data['folder'] : null,
            publishDate: is_string($data['publish_date'] ?? null) && $data['publish_date'] !== '' ? $data['publish_date'] : null,
            modificationDate: is_string($data['modification_date'] ?? null) && $data['modification_date'] !== '' ? $data['modification_date'] : null,
            isMaster: (bool) ($data['is_master'] ?? false),
            commentsCount: is_numeric($data['comments_count'] ?? null) ? (int) $data['comments_count'] : 0,
            commentsOpen: (bool) ($data['comments_open'] ?? true),
            parentId: is_numeric($data['parent_id'] ?? null) ? (int) $data['parent_id'] : 0,
            fields: $fields,
            meta: $meta,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'template' => $this->templateName,
            'slug' => $this->slug,
            'title' => $this->title,
            'status' => $this->status->value,
            'access_level' => $this->requiredLevel,
            'folder' => $this->folderPath,
            'publish_date' => $this->publishDate,
            'modification_date' => $this->modificationDate,
            'is_master' => $this->isMaster,
            'comments_count' => $this->commentsCount,
            'comments_open' => $this->commentsOpen,
            'parent_id' => $this->parentId,
            'fields' => $this->fields,
            'meta' => $this->meta,
        ];
    }
}
