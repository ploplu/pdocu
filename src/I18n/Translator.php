<?php
declare(strict_types=1);

namespace Pdocu\I18n;

/**
 * Tiny key → string translator backed by lang/<code>.php arrays.
 * Placeholders: t('saved_by', ['user' => 'jdoe']) with "{user}" in the string.
 */
final class Translator
{
    private string $lang;
    /** @var array<string,array<string,string>> */
    private array $catalogs = [];

    /** @param list<string> $languages */
    public function __construct(
        private readonly string $dir,
        private readonly array $languages,
        private readonly string $default,
    ) {
        $this->lang = $default;
    }

    /** @return list<string> */
    public function languages(): array
    {
        return $this->languages;
    }

    public function defaultLang(): string
    {
        return $this->default;
    }

    /** Display name of a language code ("de" → "Deutsch"), the code itself when unknown. */
    public function langName(string $code): string
    {
        $v = $this->t('lang_' . $code);
        return $v === 'lang_' . $code ? strtoupper($code) : $v;
    }

    public function lang(): string
    {
        return $this->lang;
    }

    public function setLang(string $lang): void
    {
        if (in_array($lang, $this->languages, true)) {
            $this->lang = $lang;
        }
    }

    /** Picks the best language from an Accept-Language header. */
    public function negotiate(string $acceptLanguage): ?string
    {
        $best = null;
        $bestQ = 0.0;
        foreach (explode(',', $acceptLanguage) as $part) {
            $bits = explode(';', trim($part));
            $code = strtolower(substr(trim($bits[0]), 0, 2));
            $q = 1.0;
            if (isset($bits[1]) && preg_match('/q=([\d.]+)/', $bits[1], $m)) {
                $q = (float)$m[1];
            }
            if (in_array($code, $this->languages, true) && $q > $bestQ) {
                $best = $code;
                $bestQ = $q;
            }
        }
        return $best;
    }

    /** @param array<string,string|int> $params */
    public function t(string $key, array $params = []): string
    {
        $s = $this->catalog($this->lang)[$key] ?? $this->catalog($this->default)[$key] ?? $this->catalog('en')[$key] ?? $key;
        foreach ($params as $k => $v) {
            $s = str_replace('{' . $k . '}', (string)$v, $s);
        }
        return $s;
    }

    /** @return array<string,string> */
    private function catalog(string $lang): array
    {
        if (!isset($this->catalogs[$lang])) {
            $file = $this->dir . '/' . $lang . '.php';
            $this->catalogs[$lang] = is_file($file) ? (array)require $file : [];
        }
        return $this->catalogs[$lang];
    }
}
