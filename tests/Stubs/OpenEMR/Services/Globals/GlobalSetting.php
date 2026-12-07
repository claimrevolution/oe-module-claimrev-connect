<?php

declare(strict_types=1);

namespace OpenEMR\Services\Globals;

/**
 * Doubles OpenEMR\Services\Globals\GlobalSetting. Only the constants and
 * constructor behaviour the module reads/exercises are reproduced; see the
 * real class for the full data type list and field-option machinery.
 */
class GlobalSetting
{
    const DATA_TYPE_BOOL = "bool";
    const DATA_TYPE_COLOR_CODE = "color_code";
    const DATA_TYPE_PASS = "pass";
    const DATA_TYPE_ENCRYPTED = "encrypted";
    const DATA_TYPE_ENCRYPTED_HASH = "encrypted_hash";
    const DATA_TYPE_DEFAULT_RANDOM_UUID = "if_empty_create_random_uuid";
    const DATA_TYPE_NUMBER = "num";
    const DATA_TYPE_TEXT = "text";

    /**
     * @param mixed $label
     * @param string|array<int|string, string> $dataType
     * @param mixed $default
     * @param mixed $description
     * @param bool $isUserSetting
     */
    public function __construct(
        protected $label,
        protected $dataType,
        protected $default,
        protected $description,
        protected $isUserSetting = false
    ) {
    }

    public function isUserSetting(): bool
    {
        return $this->isUserSetting;
    }

    public function format(): array
    {
        return [$this->label, $this->dataType, $this->default, $this->description];
    }
}
