<?php

/**
 * Text messages to parents (Phase 8, decision F16): the absent alert by SMS
 * (MSG91, through a DLT-approved template) or WhatsApp (Meta's WhatsApp
 * Cloud API, through an approved template), beside the email that always
 * goes. Off until the super admin saves a provider and switches it on
 * (Control Panel "messaging"); a message that fails never stops anything.
 *
 * Indian SMS needs DLT registration: an entity id, a sender id and each
 * template approved, which only the owner can do. WhatsApp needs a Meta
 * business account, a phone number and approved templates. Keys are saved
 * through Secret on super/integrations.php; INTEG_CRED may only point the
 * addresses at a test stand-in. Formats follow the providers' documentation
 * as of Nov 2026; re-test with the real account.
 *
 * Sign-in codes by SMS stay lib/Sms.php's, still not connected.
 */

declare(strict_types=1);

final class Messaging
{
    public const PROVIDERS = ['msg91' => 'SMS through MSG91', 'whatsapp' => 'WhatsApp Cloud API'];

    public static function provider(): string
    {
        $p = (string)get_setting('messaging_provider');
        return isset(self::PROVIDERS[$p]) ? $p : '';
    }

    public static function configured(): bool
    {
        return match (self::provider()) {
            'msg91' => (string)Secret::setting('msg91_authkey') !== '' && trim((string)get_setting('msg91_absent_template')) !== '',
            'whatsapp' => (string)Secret::setting('whatsapp_token') !== '' && trim((string)get_setting('whatsapp_phone_id')) !== ''
                && trim((string)get_setting('whatsapp_absent_template')) !== '',
            default => false,
        };
    }

    public static function on(): bool
    {
        return Features::on('messaging') && self::configured();
    }

    /** "9876543210" from what was typed, or '' when it is not an Indian mobile. */
    public static function mobile(?string $phone): string
    {
        $d = preg_replace('/\D/', '', (string)$phone);
        $d = strlen($d) > 10 ? substr($d, -10) : $d;
        return preg_match('/^[6-9]\d{9}$/', $d) ? $d : '';
    }

    /**
     * Tell a parent their child was absent from a class.
     *
     * @return bool whether the provider took the message
     */
    public static function absentAlert(string $phone, string $child, string $class): bool
    {
        $to = self::mobile($phone);
        if ($to === '' || !self::on()) {
            return false;
        }
        try {
            return self::send($to, self::provider() === 'msg91' ? (string)get_setting('msg91_absent_template') : (string)get_setting('whatsapp_absent_template'),
                ['child' => mb_substr($child, 0, 40), 'class' => mb_substr($class, 0, 80)]);
        } catch (Throwable $e) {
            error_log('absent message: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Send one template message.
     *
     * @param array<string,string> $vars in the template's own order
     * @throws RuntimeException when the provider cannot be reached
     */
    public static function send(string $to, string $template, array $vars): bool
    {
        if (self::provider() === 'msg91') {
            $r = HttpJson::send('POST', HttpJson::base('msg91_api', 'https://control.msg91.com/api/v5') . '/flow/', ['authkey' => (string)Secret::setting('msg91_authkey')],
                ['template_id' => $template, 'short_url' => '0', 'recipients' => [['mobiles' => '91' . $to] + $vars]]);
            $ok = $r['code'] < 300 && (($r['json']['type'] ?? '') === 'success');
        } else {
            $params = array_map(static fn($v) => ['type' => 'text', 'text' => (string)$v], array_values($vars));
            $r = HttpJson::send('POST', HttpJson::base('whatsapp_api', 'https://graph.facebook.com/v19.0') . '/' . rawurlencode(trim((string)get_setting('whatsapp_phone_id'))) . '/messages',
                ['Authorization' => 'Bearer ' . Secret::setting('whatsapp_token')], [
                    'messaging_product' => 'whatsapp', 'to' => '91' . $to, 'type' => 'template',
                    'template' => ['name' => $template, 'language' => ['code' => (string)(get_setting('whatsapp_lang') ?: 'en')],
                        'components' => [['type' => 'body', 'parameters' => $params]]],
                ]);
            $ok = $r['code'] < 300 && !empty($r['json']['messages'][0]['id']);
        }
        if (!$ok) {
            error_log('message to ' . substr($to, 0, 2) . '******** via ' . self::provider() . ': HTTP ' . $r['code']);
        }
        return $ok;
    }
}
