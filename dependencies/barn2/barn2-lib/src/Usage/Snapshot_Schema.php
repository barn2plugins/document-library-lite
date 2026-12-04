<?php

namespace Barn2\Plugin\Document_Library\Dependencies\Lib\Usage;

/**
 * Filters collected data down to what a plugin's schema allows.
 *
 * Supported field types:
 *  - 'int'      whole number, 0 or more (an int, or a string of digits). Decimals, negatives and text are dropped.
 *  - 'bool'     true or false (0 and 1 are accepted too). Any other value is dropped.
 *  - 'enum'     one of the fixed strings in 'values'
 *  - 'enum_list' list of fixed strings from 'values'. Anything else is grouped under 'other' if 'other' is
 *               one of the values, otherwise dropped. Duplicates are removed. An empty list is kept.
 *  - 'text_list' list of short wording the merchant typed (e.g. a button label). The only free text we collect, so
 *               it is deliberately strict: an item is kept only if it passes clean_text() (letters, numbers and
 *               basic punctuation only, no URLs, domains, emails or long digit runs, at most 'max_len' characters).
 *               Anything else is dropped whole, never cleaned up and sent. Optional 'max_items' (default 10, max 20),
 *               'max_len' (default 60, max 100) and 'exclude' (strings never sent, e.g. the plugin's default wording,
 *               compared case-insensitively). Use it only for text that is meant to be collected. The API applies
 *               the same rules again.
 *  - 'map_int'  string key => whole number, 0 or more (a frequency map). 'keys' is required: it lists the allowed
 *               keys, and any other key is grouped under 'other'. A map without 'keys' is dropped, so a key can never
 *               carry site-specific text. Counts follow the 'int' rules. Empty maps are sent as {}.
 *
 * Apart from the strict 'text_list' there is no free-text type: that is how site-specific text is kept out of the data.
 * Unknown fields are dropped, and a value that does not fit its type is dropped, not the whole snapshot.
 *
 * @package   Barn2\barn2-lib
 * @author    Barn2 Plugins <support@barn2.com>
 * @license   GPL-3.0
 * @copyright Barn2 Media Ltd
 */
class Snapshot_Schema
{
    /**
     * Largest whole payload (collector data plus the site, store and common fields), in bytes of JSON. It is checked
     * on the final payload by Usage_Snapshot. The API refuses bodies over 32 KB, so keep this below that.
     */
    const MAX_BYTES = 24576;
    const MAX_COUNT = 2147483647;
    /**
     * @param array $data   The values from the collector.
     * @param array $schema The collector's schema.
     * @return array The allowed values only.
     */
    public static function sanitize(array $data, array $schema) : array
    {
        $clean = [];
        foreach ($schema as $field => $def) {
            if (!\array_key_exists($field, $data)) {
                continue;
            }
            $value = self::coerce($data[$field], $def);
            if (null !== $value) {
                $clean[$field] = $value;
            }
        }
        return $clean;
    }
    /**
     * Case-insensitive comparison key for a text item.
     */
    private static function text_key(string $text) : string
    {
        return \function_exists('mb_strtolower') ? \mb_strtolower($text, 'UTF-8') : \strtolower($text);
    }
    /**
     * One free-text item, or null if it is not acceptable.
     *
     * This is an allow-list, not a clean-up: an item is either plain short wording that is safe to send, or it
     * is dropped entirely. It must be:
     *  - a string of valid UTF-8, with whitespace collapsed to single spaces and trimmed;
     *  - at most $max_len characters (too long is dropped, not cut, so we never send half a sentence);
     *  - made only of letters, numbers, spaces and a few punctuation marks (. , ! ? ' - & ( ) + /), which
     *    excludes tags, quotes, brackets, backticks, $, %, @, # and anything else code or markup needs;
     *  - free of anything that identifies a person or site: web addresses, domain names, email addresses and
     *    phone-number-length digit runs (more than 4 digits in total);
     *  - contains at least one letter.
     */
    private static function clean_text($text, int $max_len) : ?string
    {
        if (!\is_string($text) || \strlen($text) > $max_len * 4 || 1 !== \preg_match('//u', $text)) {
            return null;
        }
        $text = \trim((string) \preg_replace('/\\s+/u', ' ', $text));
        $len = \function_exists('mb_strlen') ? \mb_strlen($text, 'UTF-8') : \strlen($text);
        if (0 === $len || $len > $max_len) {
            return null;
        }
        if (1 !== \preg_match('/^[\\p{L}\\p{M}\\p{N} .,!?\'’&()+\\/-]+$/u', $text) || 1 !== \preg_match('/\\p{L}/u', $text)) {
            return null;
        }
        // Web addresses, domain names and email-like text (the @ is already excluded above).
        if (1 === \preg_match('#(://|www\\.|[\\p{L}\\p{N}-]\\.[\\p{L}]{2,}\\b)#iu', $text)) {
            return null;
        }
        if (\preg_match_all('/\\p{N}/u', $text) > 4) {
            return null;
        }
        return $text;
    }
    /**
     * A whole number of 0 or more from an int or a string of digits, otherwise null (never rounded or guessed).
     */
    private static function count($value) : ?int
    {
        if (\is_string($value) && 1 === \preg_match('/^\\d{1,10}$/', $value)) {
            $value = (int) $value;
        }
        return \is_int($value) && $value >= 0 && $value <= self::MAX_COUNT ? $value : null;
    }
    private static function coerce($value, array $def)
    {
        switch ($def['type'] ?? '') {
            case 'int':
                return self::count($value);
            case 'bool':
                if (\is_bool($value)) {
                    return $value;
                }
                return 0 === $value || 1 === $value ? 1 === $value : null;
            case 'enum':
                return \is_string($value) && \in_array($value, $def['values'] ?? [], \true) ? $value : null;
            case 'enum_list':
                if (!\is_array($value)) {
                    return null;
                }
                $allowed = $def['values'] ?? [];
                $fallback = \in_array('other', $allowed, \true);
                $list = [];
                foreach ($value as $item) {
                    if (!\is_string($item)) {
                        continue;
                    }
                    if (!\in_array($item, $allowed, \true)) {
                        if (!$fallback) {
                            continue;
                        }
                        $item = 'other';
                    }
                    $list[$item] = $item;
                }
                return \array_values($list);
            case 'text_list':
                if (!\is_array($value)) {
                    return null;
                }
                $max_items = \min(\max(1, (int) ($def['max_items'] ?? 10)), 20);
                $max_len = \min(\max(1, (int) ($def['max_len'] ?? 60)), 100);
                $exclude = \array_map([__CLASS__, 'text_key'], \array_filter((array) ($def['exclude'] ?? []), 'is_string'));
                $list = [];
                // Only look at the first few entries, so a huge array can't make this slow.
                foreach (\array_slice(\array_values($value), 0, 50) as $item) {
                    $item = self::clean_text($item, $max_len);
                    // A rejected item is dropped whole, never "cleaned up" and sent.
                    if (null === $item) {
                        continue;
                    }
                    $key = self::text_key($item);
                    if (\in_array($key, $exclude, \true)) {
                        continue;
                        // For example the plugin's default wording: only changed text is interesting.
                    }
                    $list[$key] = $list[$key] ?? $item;
                    if (\count($list) >= $max_items) {
                        break;
                    }
                }
                return \array_values($list);
            case 'map_int':
                if (!\is_array($value)) {
                    return null;
                }
                $allowed = $def['keys'] ?? null;
                if (!\is_array($allowed) || !$allowed) {
                    return null;
                    // A map must list its keys, so a key can never be site-specific text.
                }
                $map = [];
                foreach ($value as $key => $count) {
                    $count = self::count($count);
                    if (null === $count) {
                        continue;
                        // Not a whole number of 0 or more: dropped, never rounded.
                    }
                    $key = (string) $key;
                    $key = \in_array($key, $allowed, \true) ? $key : 'other';
                    $map[$key] = \min(($map[$key] ?? 0) + $count, self::MAX_COUNT);
                }
                return (object) $map;
        }
        return null;
        // Unknown type: never send it.
    }
}
