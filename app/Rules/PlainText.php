<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Free-text form fields (messages, notes, names) must be plain text: HTML tags such as <a>, <b> or
 * <script>, and forum [url] codes, are refused with a message the visitor can act on. A lone "<"
 * ("under < 2M") is fine — only something shaped like a tag counts. Keep in step with
 * htmlError() in resources/js/composables/useContactValidation.js.
 */
class PlainText implements ValidationRule
{
    public const PATTERN = '~<\s*/?\s*[a-z!][a-z0-9-]*(\s[^<>]*)?/?\s*>|\[/?(url|link|img)\b~i';

    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (is_string($value) && preg_match(self::PATTERN, $value)) {
            $fail('Please use plain text — HTML code (like <a> or <b>) isn\'t allowed.');
        }
    }
}
