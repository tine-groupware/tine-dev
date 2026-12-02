<?php

namespace App;

use Symfony\Component\Yaml\Yaml;

/**
 * The compose config of the stack: profiles of .pullup.yml (shipped) and pullup.yml (own, not committed), or the
 * legacy pullup.json.
 *
 * - a profile is a set of settings (composeFiles, data, ...), the settings outside of `profiles` apply to all
 *   profiles, the settings of the profile override them
 * - pullup.yml adds profiles and replaces profiles of .pullup.yml with the same name - also `default`, the profile
 *   used as long as none is selected (docker:up --profile, kept in data/state.json)
 * - pullup.json (without pullup.yml) is used as before, without profiles
 */
class Pullup
{
    public const DEFAULT_PROFILE = 'default';

    private string $baseDir;
    private State $state;
    private ?array $shipped = null;
    private ?array $own = null;
    private ?array $legacy = null;

    public function __construct(string $baseDir, State $state)
    {
        $this->baseDir = $baseDir;
        $this->state = $state;
    }

    /**
     * pullup.json without pullup.yml
     */
    public function isLegacy(): bool
    {
        return !is_file("$this->baseDir/pullup.yml") && is_file("$this->baseDir/pullup.json");
    }

    /**
     * @return string[] notes for the user, e.g. an ignored pullup.json
     */
    public function notes(): array
    {
        if (is_file("$this->baseDir/pullup.yml") && is_file("$this->baseDir/pullup.json")) {
            return ['pullup.json is ignored, pullup.yml is used'];
        }
        if ($this->isLegacy()) {
            return ['pullup.json is deprecated, ./console pullup:migrate turns it into the profile "default" of pullup.yml'];
        }
        return [];
    }

    /**
     * @return array<string, array> name => settings of the profile
     */
    public function profiles(): array
    {
        if ($this->isLegacy()) {
            return [];
        }
        return array_merge($this->shipped()['profiles'] ?? [], $this->own()['profiles'] ?? []);
    }

    public function activeProfile(): ?string
    {
        if ($this->isLegacy()) {
            return null;
        }
        $profile = $this->state->get('profile');
        return $profile !== null && isset($this->profiles()[$profile]) ? $profile : self::DEFAULT_PROFILE;
    }

    public function selectProfile(string $name): void
    {
        if ($this->isLegacy()) {
            throw new \RuntimeException('profiles need pullup.yml, found pullup.json: ./console pullup:migrate');
        }
        if (!isset($this->profiles()[$name])) {
            throw new \RuntimeException("unknown profile '$name', available: " . implode(', ', array_keys($this->profiles())));
        }
        $this->state->set('profile', $name);
    }

    /**
     * the settings of the active profile (or of pullup.json)
     */
    public function config(): array
    {
        if ($this->isLegacy()) {
            return $this->legacy();
        }
        $profile = $this->activeProfile();
        if (!isset($this->profiles()[$profile])) {
            throw new \RuntimeException("profile '$profile' is missing in .pullup.yml / pullup.yml");
        }
        return array_merge($this->globals($this->shipped()), $this->globals($this->own()), $this->profiles()[$profile]);
    }

    /**
     * persists settings: composeFiles are added to the ones of the active profile (docker:up <modules>), the others
     * replace the ones for all profiles. pullup.yml is rewritten (its comments get lost), a profile of .pullup.yml is
     * copied into it first.
     */
    public function update(array $updates): void
    {
        if ($this->isLegacy()) {
            $legacy = $this->legacy();
            foreach ($updates as $key => $value) {
                $legacy[$key] = $key === 'composeFiles' ? self::addModules($legacy[$key] ?? [], $value) : $value;
            }
            $this->legacy = $legacy;
            file_put_contents("$this->baseDir/pullup.json", json_encode($legacy, JSON_PRETTY_PRINT));
            return;
        }
        $own = $this->own();
        $profile = $this->activeProfile();
        foreach ($updates as $key => $value) {
            if ($key === 'composeFiles') {
                $own['profiles'][$profile] = ($own['profiles'][$profile] ?? $this->profiles()[$profile] ?? []);
                $own['profiles'][$profile][$key] = self::addModules($own['profiles'][$profile][$key] ?? [], $value);
            } else {
                $own[$key] = $value;
            }
        }
        $this->writeOwn($own);
    }

    private static function addModules(array $modules, array $add): array
    {
        return array_values(array_unique(array_merge($modules, $add)));
    }

    /**
     * pullup.json -> profile "default" of pullup.yml (the other settings for all profiles), pullup.json is renamed to
     * pullup.json.bak
     */
    public function migrate(): void
    {
        if (!$this->isLegacy()) {
            throw new \RuntimeException(is_file("$this->baseDir/pullup.yml") ? 'pullup.yml exists already'
                : 'no pullup.json');
        }
        $legacy = $this->legacy();
        $own = array_diff_key($legacy, ['composeFiles' => true]);
        $own['profiles'][self::DEFAULT_PROFILE] = ['composeFiles' => $legacy['composeFiles'] ?? []];
        $this->writeOwn($own);
        rename("$this->baseDir/pullup.json", "$this->baseDir/pullup.json.bak");
        $this->legacy = null;
    }

    private function writeOwn(array $own): void
    {
        file_put_contents("$this->baseDir/pullup.yml", "# own profiles and settings, see .pullup.yml and README \"pullup.yml\"\n"
            . Yaml::dump($own, 4, 2));
        $this->own = $own;
    }

    private function globals(array $file): array
    {
        return array_diff_key($file, ['profiles' => true]);
    }

    private function shipped(): array
    {
        return $this->shipped ??= $this->parseYaml("$this->baseDir/.pullup.yml");
    }

    private function own(): array
    {
        return $this->own ??= $this->parseYaml("$this->baseDir/pullup.yml");
    }

    private function legacy(): array
    {
        if ($this->legacy === null) {
            $this->legacy = json_decode((string)file_get_contents("$this->baseDir/pullup.json"), true);
            if (!is_array($this->legacy)) {
                throw new \RuntimeException('"pullup.json" contains errors');
            }
        }
        return $this->legacy;
    }

    private function parseYaml(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        try {
            $data = Yaml::parseFile($file);
        } catch (\Exception $e) {
            throw new \RuntimeException(basename($file) . ' contains errors: ' . $e->getMessage());
        }
        if ($data === null) {
            return [];
        }
        if (!is_array($data) || !is_array($data['profiles'] ?? [])) {
            throw new \RuntimeException(basename($file) . ': expected settings and a map "profiles"');
        }
        return $data;
    }
}
