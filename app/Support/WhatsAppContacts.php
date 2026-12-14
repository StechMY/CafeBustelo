<?php

namespace App\Support;

class WhatsAppContacts
{
    /** @return list<array{url: string, number: ?string, text: string}>|null Null indicates an invalid line. */
    public static function parse(?string $input): ?array
    {
        $contacts = [];
        foreach (preg_split('/[\r\n]+/', (string) $input) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $contact = self::parseLine($line);
            if (! $contact) {
                return null;
            }

            // A number and its equivalent link should get just one chance in the draw.
            $contacts[$contact['url']] ??= $contact;
        }

        return array_values($contacts);
    }

    private static function parseLine(string $line): ?array
    {
        [$path, $query] = array_pad(explode('?', $line, 2), 2, '');
        if (preg_match('~^(?:https://)?wa\.me/message/([a-z0-9_-]+)/?$~iD', $path, $match)) {
            return ['url' => 'https://wa.me/message/'.$match[1], 'number' => null, 'text' => ''];
        }

        parse_str($query, $params);
        $text = $params['text'] ?? '';
        $number = $line;
        if (preg_match('~^(?:https://)?wa\.me/([0-9]+)/?$~iD', $path, $match)) {
            $number = $match[1];
        } elseif (preg_match('~^(?:https://)?(?:(?:api|www|web)\.)?whatsapp\.com/send/?$~iD', $path)) {
            $number = $params['phone'] ?? null;
        }

        if (! is_string($number) || ! preg_match('/^[1-9][0-9]{6,14}$/D', $number) || ! is_string($text)) {
            return null;
        }

        return ['url' => 'https://wa.me/'.$number, 'number' => $number, 'text' => $text];
    }
}
