<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Filesystem;

use CouchCMS\Domain\AccessLevel;
use CouchCMS\Domain\FieldDefinition;
use CouchCMS\Domain\FieldType;
use CouchCMS\Domain\PageRecord;
use CouchCMS\Domain\PageStatus;
use CouchCMS\Domain\TemplateSchema;

/**
 * Synchronizes legacy KWebpage lifecycle hooks (page_saved / page_deleted) into content/ and SQLite indexes.
 */
final readonly class LegacyPageSyncBridge
{
    public function __construct(
        private ContentSyncService $syncService,
    ) {}

    public function onPageSaved(object $webpage): void
    {
        $props = get_object_vars($webpage);
        $pageId = is_numeric($props['id'] ?? null) ? (int) $props['id'] : 0;
        $parentId = is_numeric($props['parent_id'] ?? null) ? (int) $props['parent_id'] : 0;
        $tplName = is_string($props['tpl_name'] ?? null) ? trim($props['tpl_name']) : '';

        if ($pageId <= 0 || $parentId > 0 || $tplName === '') {
            return;
        }

        $rawSlug = is_string($props['page_name'] ?? null) ? trim($props['page_name']) : '';
        $slug = $rawSlug !== '' ? $rawSlug : 'page-' . $pageId;

        $fieldDefs = [];
        $fieldValues = [];
        $rawFields = $props['fields'] ?? [];

        if (is_array($rawFields)) {
            foreach ($rawFields as $fieldObj) {
                if (!is_object($fieldObj)) {
                    continue;
                }
                $fVars = get_object_vars($fieldObj);
                $fname = is_string($fVars['name'] ?? null) ? trim($fVars['name']) : '';
                if ($fname === '' || !empty($fVars['system']) || !empty($fVars['deleted'])) {
                    continue;
                }

                $ftypeStr = is_string($fVars['k_type'] ?? null) ? strtolower($fVars['k_type']) : 'text';
                $fieldDefs[] = new FieldDefinition(
                    name: $fname,
                    type: FieldType::tryFrom($ftypeStr) ?? FieldType::Text,
                    label: is_string($fVars['label'] ?? null) ? $fVars['label'] : '',
                    searchType: is_string($fVars['search_type'] ?? null) ? $fVars['search_type'] : 'text',
                    order: is_numeric($fVars['k_order'] ?? null) ? (int) $fVars['k_order'] : 0,
                    required: (bool) ($fVars['required'] ?? false),
                );

                $value = method_exists($fieldObj, 'get_data') ? $fieldObj->get_data() : ($fVars['data'] ?? '');
                $fieldValues[$fname] = $value;
            }
        }

        $schema = new TemplateSchema(
            name: $tplName,
            title: is_string($props['tpl_title'] ?? null) ? $props['tpl_title'] : $tplName,
            description: is_string($props['tpl_desc'] ?? null) ? $props['tpl_desc'] : '',
            clonable: (bool) ($props['tpl_is_clonable'] ?? false),
            commentable: (bool) ($props['tpl_is_commentable'] ?? false),
            dynamicFolders: (bool) ($props['tpl_dynamic_folders'] ?? false),
            nestedPages: (bool) ($props['tpl_nested_pages'] ?? false),
            gallery: (bool) ($props['tpl_gallery'] ?? false),
            hasGlobals: (bool) ($props['tpl_has_globals'] ?? false),
            hidden: (bool) ($props['tpl_is_hidden'] ?? false),
            accessLevel: AccessLevel::fromRaw(is_numeric($props['tpl_access_level'] ?? null) ? (int) $props['tpl_access_level'] : 0),
            order: is_numeric($props['tpl_order'] ?? null) ? (int) $props['tpl_order'] : 0,
            fields: $fieldDefs,
        );

        $publishDate = is_string($props['publish_date'] ?? null) && $props['publish_date'] !== '' ? $props['publish_date'] : null;

        $pageRecord = new PageRecord(
            id: $pageId,
            templateName: $tplName,
            slug: $slug,
            title: is_string($props['page_title'] ?? null) ? $props['page_title'] : $slug,
            status: PageStatus::fromLegacyPage(is_numeric($props['status'] ?? null) ? (int) $props['status'] : 0, $publishDate),
            accessLevel: AccessLevel::fromRaw(is_numeric($props['access_level'] ?? null) ? (int) $props['access_level'] : 0),
            folderPath: is_string($props['folder_name'] ?? null) && $props['folder_name'] !== '' ? $props['folder_name'] : null,
            publishDate: $publishDate,
            modificationDate: is_string($props['modification_date'] ?? null) && $props['modification_date'] !== '' ? $props['modification_date'] : null,
            isMaster: (bool) ($props['is_master'] ?? false),
            commentsCount: is_numeric($props['comments_count'] ?? null) ? (int) $props['comments_count'] : 0,
            commentsOpen: (bool) ($props['comments_open'] ?? true),
            parentId: $parentId,
            fields: $fieldValues,
        );

        $this->syncService->saveSchema($schema);
        $this->syncService->savePage($pageRecord, $schema);
    }

    public function onPageDeleted(object $webpage): void
    {
        $props = get_object_vars($webpage);
        $pageId = is_numeric($props['id'] ?? null) ? (int) $props['id'] : 0;
        $parentId = is_numeric($props['parent_id'] ?? null) ? (int) $props['parent_id'] : 0;
        $tplName = is_string($props['tpl_name'] ?? null) ? trim($props['tpl_name']) : '';

        if ($pageId <= 0 || $parentId > 0 || $tplName === '') {
            return;
        }

        $rawSlug = is_string($props['page_name'] ?? null) ? trim($props['page_name']) : '';
        $slug = $rawSlug !== '' ? $rawSlug : 'page-' . $pageId;

        $this->syncService->deletePage($tplName, $slug);
    }
}
