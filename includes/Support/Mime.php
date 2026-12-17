<?php

namespace MelloDesk\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Just enough email parsing for support: headers, the plain text part (or HTML turned into text),
 * and cutting off the quoted history under a reply.
 */
class Mime
{
    /** @return array{email:string, name:?string, subject:string, body:string, message_id:?string, in_reply_to:?string, references:list<string>, to:list<string>, auto:bool} */
    public static function parse(string $raw): array
    {
        [$head, $body] = self::split($raw);
        $h = self::headers($head);
        $text = self::text($h, $body);
        [$name, $email] = self::address($h['from'] ?? '');
        $sender = $email;
        // Contact forms and shop plugins send from the site's own address with the customer in Reply-To.
        [$rname, $remail] = self::address($h['reply-to'] ?? '');
        if ($remail !== '' && $remail !== $email && filter_var($remail, FILTER_VALIDATE_EMAIL) && self::robot_sender($email)) {
            [$name, $email] = [$rname ?: (self::robot_name($name) ? null : $name), $remail];
        }
        $bounce = self::bounce($h, $body, $sender);

        $auto = (isset($h['auto-submitted']) && strtolower($h['auto-submitted']) !== 'no')
            || in_array(strtolower($h['precedence'] ?? ''), ['bulk', 'junk', 'auto_reply', 'list'], true)
            || isset($h['x-autoreply']) || isset($h['x-autorespond']) || $bounce !== null;

        return [
            'files' => self::files($h, $body),
            'email' => $email,
            'name' => $name,
            'subject' => self::decode($h['subject'] ?? ''),
            'body' => $text,
            'message_id' => $h['message-id'] ?? null,
            'in_reply_to' => $h['in-reply-to'] ?? null,
            'references' => preg_split('/\s+/', trim($h['references'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
            'to' => array_values(array_filter(array_map('trim', explode(',', ($h['to'] ?? '').','.($h['cc'] ?? '').','.($h['delivered-to'] ?? ''))))),
            'cc' => self::addresses(($h['to'] ?? '').','.($h['cc'] ?? '')),
            'auto' => $auto,
            'bounce' => $bounce,
        ];
    }

    /** Plain email addresses from an address list header ("A <a@x>, b@y"). @return list<string> */
    public static function addresses(string $v): array
    {
        $out = [];
        foreach (preg_split('/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', self::decode($v)) as $part) {
            [, $e] = self::address($part);
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && ! in_array($e, $out, true)) {
                $out[] = $e;
            }
        }

        return $out;
    }

    /** Sent by a website or a robot, not typed by a person (wordpress@, noreply@, forms@ …) — or by our own domain. */
    public static function robot_sender(string $email): bool
    {
        $local = strtolower(strstr($email, '@', true) ?: '');
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));
        if (preg_match('/^(wordpress|no-?reply|do-?not-?reply|forms?|contact|notifications?|notify|mailer|website|web|wp|info-?form|woocommerce|store|shop)$/', $local)) {
            return true;
        }
        if (function_exists('home_url')) {
            $site = strtolower(preg_replace('/^www\./', '', (string) wp_parse_url(home_url(), PHP_URL_HOST)));
            $support = strtolower(substr(strrchr((string) \MelloDesk\Settings::get('support_from_email'), '@') ?: '', 1));
            if ($domain !== '' && ($domain === $site || $domain === $support)) {
                return true;
            }
        }

        return false;
    }

    private static function robot_name(?string $name): bool
    {
        return $name === null || $name === '' || (bool) preg_match('/wordpress|no-?reply|form|website|notification/i', $name);
    }

    /**
     * A delivery failure report (bounce) for an email we sent: who could not get it, why, and our message's id.
     * @return array{to:string, reason:string, ids:list<string>}|null
     */
    public static function bounce(array $h, string $body, string $from): ?array
    {
        $type = strtolower($h['content-type'] ?? '');
        $is_report = str_contains($type, 'multipart/report') && str_contains($type, 'delivery-status');
        $robot = (bool) preg_match('/^(mailer-daemon|postmaster|mail-daemon|bounces?)@/i', $from);
        $subj = self::decode($h['subject'] ?? '');
        if (! $is_report && ! ($robot && preg_match('/undeliver|delivery (status|failure|has failed)|returned mail|failure notice|could not be delivered|mail delivery failed/i', $subj))) {
            return null;
        }
        $flat = str_replace("\r\n", "\n", $body);
        if (preg_match('/Content-Transfer-Encoding:\s*base64/i', $flat)) { // some servers base64 the report parts
            $flat .= "\n".preg_replace_callback('/\n\n([A-Za-z0-9+\/=\n]{40,})\n/', fn ($m) => "\n\n".base64_decode(preg_replace('/\s+/', '', $m[1]))."\n", $flat); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a base64 email part (RFC 2045), not hiding code.
        }
        $to = '';
        if (preg_match('/^(?:Final|Original)-Recipient:\s*rfc822;\s*<?([^\s>]+@[^\s>]+)>?/mi', $flat, $m)) {
            $to = strtolower($m[1]);
        } elseif (preg_match('/<([^\s>@]+@[^\s>]+)>[:\s]/', $flat, $m)) {
            $to = strtolower($m[1]);
        }
        $reason = '';
        if (preg_match('/^Diagnostic-Code:\s*(?:smtp;\s*)?(.+(?:\n[ \t].+)*)/mi', $flat, $m)) {
            $reason = preg_replace('/\s+/', ' ', $m[1]);
        } elseif (preg_match('/^Status:\s*(\d\.\d+\.\d+)/mi', $flat, $m)) {
            $reason = 'status '.$m[1];
        } elseif (preg_match('/(user unknown|does not exist|mailbox (?:is )?(?:full|unavailable)|address not found|no such user)[^\n]*/i', $flat, $m)) {
            $reason = $m[0];
        }
        $ids = [];
        if (preg_match_all('/^(?:Message-ID|In-Reply-To|References):\s*((?:<[^>]+>\s*)+)/mi', $flat, $mm)) {
            foreach ($mm[1] as $list) {
                foreach (preg_split('/\s+/', trim($list)) as $id) {
                    $id = trim($id, '<> ');
                    if ($id !== '' && ! in_array($id, $ids, true) && $id !== trim((string) ($h['message-id'] ?? ''), '<> ')) {
                        $ids[] = $id;
                    }
                }
            }
        }

        return ['to' => $to, 'reason' => trim(mb_substr($reason, 0, 200)), 'ids' => $ids];
    }

    /** Remove "On … wrote:" and everything after it, and lines that start with ">". */
    public static function strip_quoted(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);
        $cut = [
            '/^On .{3,200}wrote:\s*$/mi',                 // Gmail, Apple Mail
            '/^On [^\n]{3,200}\n[^\n]{0,80}wrote:\s*$/mi',  // Gmail when the line is wrapped
            '/^-{2,}\s*Original Message\s*-{2,}/mi',      // Outlook
            '/^From: .+\n(Sent|Date): /mi',               // Outlook
            '/^Le .{3,200}a écrit\s?:\s*$/mi',
            '/^Am .{3,200}schrieb .{0,100}:\s*$/mi',
        ];
        foreach ($cut as $re) {
            if (preg_match($re, $text, $m, PREG_OFFSET_CAPTURE) && $m[0][1] > 0) {
                $text = substr($text, 0, $m[0][1]);
            }
        }
        $lines = array_filter(explode("\n", $text), fn ($l) => ! str_starts_with(ltrim($l), '>'));

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /** @return array{0:string,1:string} */
    private static function split(string $raw): array
    {
        $raw = str_replace("\r\n", "\n", $raw);
        $pos = strpos($raw, "\n\n");

        return $pos === false ? [$raw, ''] : [substr($raw, 0, $pos), substr($raw, $pos + 2)];
    }

    /** @return array<string,string> lower-case names, first value wins */
    private static function headers(string $head): array
    {
        $head = preg_replace("/\n[ \t]+/", ' ', $head);
        $out = [];
        foreach (explode("\n", $head) as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }
            [$k, $v] = explode(':', $line, 2);
            $k = strtolower(trim($k));
            $out[$k] ??= trim($v);
        }

        return $out;
    }

    private static function text(array $h, string $body, int $depth = 0): string
    {
        $type = strtolower($h['content-type'] ?? 'text/plain');
        if ($depth < 5 && str_starts_with($type, 'multipart/') && preg_match('/boundary="?([^";]+)"?/i', $h['content-type'], $b)) {
            $plain = $html = null;
            foreach (explode('--'.$b[1], $body) as $part) {
                $part = ltrim($part, "\n");
                if ($part === '' || str_starts_with($part, '--')) {
                    continue;
                }
                [$ph, $pb] = self::split($part);
                $ph = self::headers($ph);
                $ptype = strtolower($ph['content-type'] ?? 'text/plain');
                if (str_contains(strtolower($ph['content-disposition'] ?? ''), 'attachment')) {
                    continue;
                }
                if (str_starts_with($ptype, 'multipart/')) {
                    $plain ??= self::text($ph, $pb, $depth + 1) ?: null;
                } elseif (str_starts_with($ptype, 'text/plain')) {
                    $plain ??= self::body($ph, $pb);
                } elseif (str_starts_with($ptype, 'text/html')) {
                    $html ??= self::body($ph, $pb);
                }
            }

            // The HTML part is what the customer saw: paragraphs, bold and links as written. The plain part is
            // often hard-wrapped at 72 characters and full of "[image: …]" and "<https://…>" leftovers.
            $from_html = $html !== null ? self::html_to_text((string) $html) : '';

            return trim($from_html !== '' ? $from_html : self::tidy_plain((string) $plain));
        }
        $text = self::body($h, $body);

        return trim(str_starts_with($type, 'text/html') ? self::html_to_text($text) : self::tidy_plain($text));
    }

    /**
     * Every attached file (and inline pictures that are not tiny logos), decoded.
     * @return list<array{name:string,type:string,data:string}>
     */
    public static function files(array $h, string $body, int $depth = 0): array
    {
        $out = [];
        $type = strtolower($h['content-type'] ?? 'text/plain');
        if ($depth > 5 || ! str_starts_with($type, 'multipart/') || ! preg_match('/boundary="?([^";]+)"?/i', $h['content-type'], $b)) {
            return $out;
        }
        foreach (explode('--'.$b[1], $body) as $part) {
            $part = ltrim($part, "\n");
            if ($part === '' || str_starts_with($part, '--')) {
                continue;
            }
            [$ph, $pb] = self::split($part);
            $ph = self::headers($ph);
            $ptype = strtolower($ph['content-type'] ?? 'text/plain');
            if (str_starts_with($ptype, 'multipart/')) {
                $out = array_merge($out, self::files($ph, $pb, $depth + 1));
                continue;
            }
            $disp = strtolower($ph['content-disposition'] ?? '');
            $name = self::filename($ph);
            $is_file = str_contains($disp, 'attachment') || ($name !== '' && ! str_starts_with($ptype, 'text/'));
            if (! $is_file) {
                continue;
            }
            $enc = strtolower($ph['content-transfer-encoding'] ?? '');
            $data = match ($enc) {
                'base64' => (string) base64_decode(preg_replace('/\s+/', '', $pb)), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a base64 email part (RFC 2045), not hiding code.
                'quoted-printable' => quoted_printable_decode($pb),
                default => $pb,
            };
            // Small inline images are signatures and logos, not what the customer meant to send.
            if (str_contains($disp, 'inline') && str_starts_with($ptype, 'image/') && strlen($data) < 8000) {
                continue;
            }
            if ($data === '') {
                continue;
            }
            $out[] = ['name' => $name !== '' ? $name : 'attachment-'.(count($out) + 1), 'type' => trim(explode(';', $ptype)[0]), 'data' => $data];
        }

        return $out;
    }

    /** filename= / filename*= (RFC 2231) / name= on the content type. */
    private static function filename(array $ph): string
    {
        foreach ([$ph['content-disposition'] ?? '', $ph['content-type'] ?? ''] as $hv) {
            if (preg_match("/(?:file)?name\*=([^']*)'[^']*'([^;]+)/i", $hv, $m)) {
                $v = rawurldecode(trim($m[2], ' "'));

                return strtolower($m[1]) !== 'utf-8' && $m[1] !== '' ? self::to_utf8($v, $m[1]) : $v;
            }
            if (preg_match('/(?:file)?name="?([^";]+)"?/i', $hv, $m)) {
                return self::decode(trim($m[1]));
            }
        }

        return '';
    }

    private static function body(array $h, string $body): string
    {
        $enc = strtolower($h['content-transfer-encoding'] ?? '');
        $body = match ($enc) {
            'base64' => (string) base64_decode(preg_replace('/\s+/', '', $body)), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a base64 email part (RFC 2045), not hiding code.
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
        if (preg_match('/charset="?([\w-]+)"?/i', $h['content-type'] ?? '', $c) && strtolower($c[1]) !== 'utf-8') {
            $body = self::to_utf8($body, $c[1]);
        }

        return $body;
    }

    /** Email HTML → clean text: no quoted history, signatures of tracking tools, hidden text or pictures. */
    public static function html_to_text(string $html): string
    {
        $html = self::strip_noise($html);
        $html = preg_replace('#<(script|style|head|title)[^>]*>.*?</\1>#is', '', $html);
        $html = preg_replace('#<blockquote.*?</blockquote>#is', '', $html); // quoted history (if the DOM step could not run)
        $html = preg_replace('#<img\b[^>]*>#i', '', $html); // pictures arrive as attachments
        // Links stay links: "[my order](https://…)" — the thread shows the words as a link, the AI reads both.
        $html = preg_replace_callback('#<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', function ($m) {
            $label = trim(preg_replace('/\s+/', ' ', html_entity_decode(wp_strip_all_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $url = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (! preg_match('#^https?://#i', $url)) {
                return $m[2];
            }
            $url = str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $url);
            if ($label === '' || str_contains($label, preg_replace('#^https?://(www\.)?#i', '', rtrim($url, '/'))) || preg_match('#^https?://#i', $label)) {
                return ' '.$url.' '; // the address itself was the text
            }

            return '['.str_replace(['[', ']'], ['(', ')'], $label).']('.$url.')';
        }, $html);
        // Bold stays bold (the thread shows **text** in bold); spaces go outside the markers.
        $html = preg_replace_callback('#<(b|strong)\b[^>]*>(.*?)</\1>#is', function ($m) {
            $inner = strip_tags($m[2]); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- scripts and styles are already removed by strip_noise(); spacing must stay as written.
            if (trim(html_entity_decode($inner, ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
                return $m[2];
            }
            preg_match('/^(\s*)(.*?)(\s*)$/s', $inner, $x);

            return $x[1].'**'.$x[2].'**'.$x[3];
        }, $html);
        $html = preg_replace('#<li\b[^>]*>#i', "\n- ", $html);
        $html = preg_replace('#<br\s*/?>|</(p|div|li|tr|h\d|table|ul|ol)>#i', "\n", $html);
        $html = preg_replace('#<(p|div|h\d|table|ul|ol)\b[^>]*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- scripts and styles are already removed by strip_noise(); spacing must stay as written.
        $text = str_replace(["\u{00A0}", "\r"], [' ', ''], $text);
        $text = preg_replace('/[ \t]+/', ' ', $text);
        $text = preg_replace('/ *\n */', "\n", $text);

        return trim(preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /**
     * Remove what no person wrote: quoted history (Gmail, Outlook, Yahoo, Apple Mail), tracking-tool signatures
     * (Mailtrack, Mailsuite …), tracking pixels and hidden text.
     */
    public static function strip_noise(string $html): string
    {
        if (! class_exists('DOMDocument') || trim($html) === '') {
            return $html;
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadHTML('<?xml encoding="utf-8"?><div id="mellodesk-root">'.$html.'</div>', LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (! $ok) {
            return $html;
        }
        $xp = new \DOMXPath($doc);
        $gone = [];
        $q = [
            '//script', '//style', '//head', '//title', '//blockquote',
            "//*[contains(concat(' ', normalize-space(@class), ' '), ' gmail_quote ') or contains(@class, 'gmail_quote_container')]",
            "//*[@id='mt-signature' or contains(@class, 'mailtrack') or contains(@class, 'mailsuite') or contains(@id, 'mailsuite')]",
            "//*[starts-with(@id, 'yahoo_quoted') or contains(@class, 'yahoo_quoted')]",
            "//*[contains(@class, 'moz-cite-prefix')]",
        ];
        foreach ($q as $path) {
            foreach ($xp->query($path) ?: [] as $n) {
                $gone[] = $n;
            }
        }
        // Outlook and Apple Mail: everything from the reply header on is the old thread.
        foreach ($xp->query("//*[@id='divRplyFwdMsg' or @id='appendonsend' or @id='x_divRplyFwdMsg' or @name='messageReplySection']") ?: [] as $n) {
            for ($x = $n; $x; $x = $x->nextSibling) {
                $gone[] = $x;
            }
            if ($n->previousSibling && strtolower($n->previousSibling->nodeName) === 'hr') {
                $gone[] = $n->previousSibling;
            }
        }
        // Hidden text and 0-size things (tracking pixels, preheaders).
        foreach ($xp->query('//*[@style]') ?: [] as $n) {
            $st = strtolower(preg_replace('/\s+/', '', $n->getAttribute('style')));
            if (str_contains($st, 'display:none') || preg_match('/(^|;)font-size:0(px|pt|em)?(;|$)/', $st) || str_contains($st, 'visibility:hidden')) {
                $gone[] = $n;
            }
        }
        foreach ($gone as $n) {
            if ($n->parentNode) {
                $n->parentNode->removeChild($n);
            }
        }
        $root = $doc->getElementById('mellodesk-root') ?: $doc->documentElement;
        $out = '';
        foreach ($root ? $root->childNodes : [] as $c) {
            $out .= $doc->saveHTML($c);
        }

        return $out;
    }

    /** Plain-text email made readable: hard-wrapped lines joined, "[image: …]" dropped, "<https://…>" shown as a link. */
    public static function tidy_plain(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);
        $text = preg_replace('/\[image: [^\]]*\]\s*/i', '', $text);
        $text = preg_replace('/\s*<(https?:\/\/[^>\s]+)>/i', ' $1', $text);
        $lines = explode("\n", $text);
        $out = [];
        foreach ($lines as $i => $l) {
            $prev = $out ? $out[count($out) - 1] : null;
            $wrapped = $prev !== null && $prev !== '' && trim($l) !== '' && mb_strlen($prev) >= 60 && mb_strlen($prev) <= 80
                && ! preg_match('/^\s*([-*•>]|\d+[.)])\s/u', $l) && ! preg_match('/[.:!?]$/', rtrim($prev)) && ! str_starts_with(ltrim($l), '>');
            if ($wrapped) {
                $out[count($out) - 1] = rtrim($prev).' '.ltrim($l);
            } else {
                $out[] = rtrim($l);
            }
        }

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $out)));
    }

    private static function decode(string $v): string
    {
        $d = function_exists('iconv_mime_decode') ? iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : false;
        if ($d === false && function_exists('mb_decode_mimeheader')) {
            $d = mb_decode_mimeheader($v);
        }

        return trim($d !== false ? $d : $v);
    }

    /** Text in a charset PHP knows, converted to UTF-8; unknown charsets are left as they are. */
    private static function to_utf8(string $v, string $charset): string
    {
        try {
            $out = mb_convert_encoding($v, 'UTF-8', $charset);
        } catch (\ValueError $e) { // a charset PHP doesn't know
            return $v;
        }

        return is_string($out) && $out !== '' ? $out : $v;
    }

    /** @return array{0:?string,1:string} name, email */
    public static function address(string $v): array
    {
        $v = self::decode($v);
        if (preg_match('/^\s*"?([^"<]*?)"?\s*<([^>]+)>/', $v, $m)) {
            return [trim($m[1]) ?: null, strtolower(trim($m[2]))];
        }

        return [null, strtolower(trim($v))];
    }
}
