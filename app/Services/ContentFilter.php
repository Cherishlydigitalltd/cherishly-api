<?php

namespace App\Services;

/**
 * Masks offensive words in what guests write (wishes, names, spray messages)
 * before anyone sees it. A short list on purpose: hosts can still hide,
 * report or block anything it misses.
 */
class ContentFilter
{
    private const WORDS = [
        'fuck', 'fucking', 'fucker', 'motherfucker', 'shit', 'bullshit', 'bitch', 'bastard', 'asshole',
        'dick', 'pussy', 'cunt', 'whore', 'slut', 'nigger', 'nigga', 'faggot', 'fag', 'retard',
        'wanker', 'twat', 'prick', 'cock', 'ashawo', 'olosho', 'mumu', 'ode', 'werey', 'oloriburuku',
        'dickhead', 'dumbass', 'jackass',
    ];

    public static function clean(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }
        $pattern = '/\b(' . implode('|', array_map('preg_quote', self::WORDS)) . ')\b/iu';

        return preg_replace_callback($pattern, fn ($m) => mb_substr($m[1], 0, 1) . str_repeat('*', max(1, mb_strlen($m[1]) - 1)), $text);
    }
}
