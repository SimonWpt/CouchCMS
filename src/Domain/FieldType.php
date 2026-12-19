<?php

declare(strict_types=1);

namespace CouchCMS\Domain;

enum FieldType: string
{
    case Text = 'text';
    case Password = 'password';
    case Textarea = 'textarea';
    case Richtext = 'richtext';
    case Markdown = 'markdown';
    case Css = 'css';
    case Image = 'image';
    case Thumbnail = 'thumbnail';
    case File = 'file';
    case Radio = 'radio';
    case Checkbox = 'checkbox';
    case Dropdown = 'dropdown';
    case Group = 'group';
    case Message = 'message';
    case Hidden = 'hidden';
    case Relation = 'relation';
    case Repeatable = 'repeatable';
    case Mosaic = 'mosaic';
    case PageBuilder = 'page_builder';
    case SecureFile = 'securefile';
    case DateTime = 'datetime';

    public function extractedExtension(): ?string
    {
        return match ($this) {
            self::Richtext, self::Textarea => 'html',
            self::Markdown => 'md',
            self::Css => 'css',
            default => null,
        };
    }

    public function isNumericSearchable(): bool
    {
        return $this === self::DateTime;
    }
}
