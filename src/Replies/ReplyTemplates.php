<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use DateTimeImmutable;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyTemplateRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Timestamps;

/**
 * Reusable reply text. A template holds placeholders for the names of the review's location and
 * provider, which the reply form fills; a reply that still holds one is not sent. Who may change
 * templates is `ReviewPolicy`'s to say.
 */
final class ReplyTemplates
{
    /** The placeholders a template may hold. */
    public const array PLACEHOLDERS = ['{location}', '{provider}'];

    /** A word in braces, which is a placeholder whether or not it is one of ours. */
    private const string PLACEHOLDER = '/\{[A-Za-z_]+\}/';

    /**
     * Why this text may not be sent as a reply, or null where no placeholder is left in it.
     */
    public static function unfilled(string $text): ?string
    {
        return preg_match(self::PLACEHOLDER, $text, $found) === 1
            ? sprintf('The reply still holds the placeholder %s. Replace it with the name, or take it out.', $found[0])
            : null;
    }

    /**
     * Every template, by name.
     *
     * @return list<array{id: int, name: string, text: string}>
     */
    public function all(): array
    {
        // A site that upgraded and has not migrated yet keeps its reviews page, with no templates
        $record = new ReplyTemplateRecord;

        if (! $record->getConnection()->getSchemaBuilder()->hasTable($record->getTable())) {
            return [];
        }

        $templates = [];

        foreach (ReplyTemplateRecord::query()->orderBy('name')->orderBy('id')->get() as $record) {
            $id = $record->getAttribute('id');

            $templates[] = [
                'id' => is_numeric($id) ? (int) $id : 0,
                'name' => Values::str($record->getAttribute('name')),
                'text' => Values::str($record->getAttribute('text')),
            ];
        }

        return $templates;
    }

    /**
     * Why these may not be saved as a template, or null where they may.
     */
    public function refusal(string $name, string $text): ?string
    {
        if (trim($name) === '' || mb_strlen($name) > 255) {
            return 'Give the template a name of up to 255 characters.';
        }

        if (trim($text) === '') {
            return 'The template has no text.';
        }

        if (strlen($text) > ReviewReplies::MAX_BYTES) {
            return sprintf('The template is %d bytes, over the %d-byte limit Google sets on a reply.', strlen($text), ReviewReplies::MAX_BYTES);
        }

        // Any braces, so that a mistyped placeholder such as `{provider name}` is caught here
        preg_match_all('/\{[^{}]*\}/', $text, $found);
        $unknown = array_diff($found[0], self::PLACEHOLDERS);

        return $unknown === [] ? null : sprintf('%s is not a placeholder. Use %s.', implode(', ', $unknown), implode(' or ', self::PLACEHOLDERS));
    }

    /**
     * Save a new template, or change the one named, and answer its id; null where the one named is gone.
     */
    public function save(?int $id, string $name, string $text, string $by, DateTimeImmutable $at): ?int
    {
        $record = $id === null ? new ReplyTemplateRecord : ReplyTemplateRecord::query()->find($id);

        if (! $record instanceof ReplyTemplateRecord) {
            return null;
        }

        $record->fill(['name' => trim($name), 'text' => $text, 'updated_by' => $by, 'updated_at' => Timestamps::column($at)])->save();
        $saved = $record->getKey();

        return is_numeric($saved) ? (int) $saved : null;
    }

    public function delete(int $id): void
    {
        ReplyTemplateRecord::query()->whereKey($id)->delete();
    }
}
