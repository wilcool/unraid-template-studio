<?php
declare(strict_types=1);
/*
 * One <Config> entry.
 *
 * Unraid stores two values in one element (PHASE0_REPORT F1):
 *   - the `Default` attribute: the template's suggested value
 *   - the element text: the current value, which may differ
 * Both are kept. Masking is presentation only (docs/DATA_MODEL.md §6) and must
 * never be described as encryption.
 */

namespace TemplateStudio\Domain;

final class ConfigEntry
{
    public function __construct(
        public readonly string $id,
        public readonly int $order,
        public readonly string $name,
        public readonly string $target,
        public readonly string $default,
        public readonly string $value,
        public readonly string $mode,
        public readonly string $description,
        public readonly string $type,
        public readonly string $display,
        public readonly bool $required,
        public readonly bool $mask,
        /** @var array<string,string> attributes this build does not know */
        public readonly array $unknownAttributes = [],
        /** True when the element has child nodes (text value form, F1) */
        public readonly bool $hasTextValue = false,
    ) {}

    /**
     * @param bool $redactSecrets replaces the value of masked entries with a
     *        placeholder. Used for diffs, exports and logs — never for the
     *        editor, which needs the real value to edit it.
     */
    public function toArray(bool $redactSecrets = false): array
    {
        $hide = $this->mask && $redactSecrets;
        return [
            'id'                => $this->id,
            'order'             => $this->order,
            'name'              => $this->name,
            'target'            => $this->target,
            'default'           => $hide ? '[redacted]' : $this->default,
            'value'             => $hide ? '[redacted]' : $this->value,
            'mode'              => $this->mode,
            'description'       => $this->description,
            'type'              => $this->type,
            'display'           => $this->display,
            'required'          => $this->required,
            'mask'              => $this->mask,
            'hasTextValue'      => $this->hasTextValue,
            'unknownAttributes' => $this->unknownAttributes,
        ];
    }
}
