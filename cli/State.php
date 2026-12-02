<?php

namespace App;

/**
 * state of the console kept between commands (data/state.json): the selected profile of pullup.yml and the dataset
 * selected by data:use
 */
class State
{
    private string $file;
    private array $data = [];

    public function __construct(string $baseDir)
    {
        $this->file = "$baseDir/data/state.json";
        if (is_file($this->file)) {
            $this->data = json_decode((string)file_get_contents($this->file), true) ?: [];
        }
    }

    public function get(string $key): ?string
    {
        $value = $this->data[$key] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }

    public function set(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($this->data[$key]);
        } else {
            $this->data[$key] = $value;
        }
        if (!is_dir(dirname($this->file))) {
            mkdir(dirname($this->file), 0777, true);
        }
        file_put_contents($this->file, json_encode($this->data, JSON_PRETTY_PRINT) . "\n");
    }
}
