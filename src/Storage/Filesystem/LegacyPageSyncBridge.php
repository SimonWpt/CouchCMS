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

        $tplLevel = self::intProp($props, 'tpl_access_level');
        $clonable = (bool) ($props['tpl_is_clonable'] ?? false);
        $isMaster = (bool) ($props['is_master'] ?? false);

        // the folder the page resides in (not $folder_name, which is the folder of a folder *view*)
        $folderName = null;
        $folderLevel = 0;
        $folderId = self::intProp($props, 'page_folder_id', -1);
        if ($folderId > 0 && is_object($props['folder'] ?? null)) {
            $folderVars = get_object_vars($props['folder']);
            $folderName = is_string($folderVars['name'] ?? null) && $folderVars['name'] !== '' ? $folderVars['name'] : null;
            $folderLevel = self::intProp($folderVars, 'access_level');
        }

        $schema = new TemplateSchema(
            name: $tplName,
            title: is_string($props['tpl_title'] ?? null) ? $props['tpl_title'] : $tplName,
            description: is_string($props['tpl_desc'] ?? null) ? $props['tpl_desc'] : '',
            clonable: $clonable,
            commentable: (bool) ($props['tpl_is_commentable'] ?? false),
            dynamicFolders: (bool) ($props['tpl_dynamic_folders'] ?? false),
            nestedPages: (bool) ($props['tpl_nested_pages'] ?? false),
            gallery: (bool) ($props['tpl_gallery'] ?? false),
            hasGlobals: (bool) ($props['tpl_has_globals'] ?? false),
            hidden: (bool) ($props['tpl_is_hidden'] ?? false),
            accessLevel: $tplLevel,
            order: self::intProp($props, 'tpl_order'),
            fields: $fieldDefs,
            executable: (bool) ($props['tpl_is_executable'] ?? true),
            type: is_string($props['tpl_type'] ?? null) ? $props['tpl_type'] : '',
        );

        $publishDate = is_string($props['publish_date'] ?? null) && $props['publish_date'] !== '' ? $props['publish_date'] : null;

        $pageRecord = new PageRecord(
            id: $pageId,
            templateName: $tplName,
            slug: $slug,
            title: is_string($props['page_title'] ?? null) ? $props['page_title'] : $slug,
            status: PageStatus::fromLegacyPage(self::intProp($props, 'status'), $publishDate),
            // effective level: what the template and the folder demand is inherited by the page
            accessLevel: AccessLevel::effectiveRequirement(
                self::intProp($props, 'access_level'),
                $tplLevel,
                $folderLevel,
                $clonable,
                $isMaster,
            ),
            folderPath: $folderName,
            publishDate: $publishDate,
            modificationDate: is_string($props['modification_date'] ?? null) && $props['modification_date'] !== '' ? $props['modification_date'] : null,
            isMaster: $isMaster,
            commentsCount: self::intProp($props, 'comments_count'),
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

        // the id keeps the delete from touching a directory that meanwhile belongs to another page
        $this->syncService->deletePage($tplName, $slug, $pageId);
    }

    /**
     * @param array<array-key, mixed> $props
     */
    private static function intProp(array $props, string $key, int $default = 0): int
    {
        return is_numeric($props[$key] ?? null) ? (int) $props[$key] : $default;
    }
}
