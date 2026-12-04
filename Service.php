<?php

declare(strict_types=1);

/**
 * Talkieon Live Chat for FOSSBilling.
 *
 * Adds the Talkieon live chat and AI support widget to every client area page,
 * and tells it which client is signed in, so the AI can look up their services
 * and invoices without asking them to prove who they are.
 *
 * @license Apache-2.0
 */

namespace Box\Mod\Talkieon;

use FOSSBilling\Config;
use FOSSBilling\InjectionAwareInterface;
use FOSSBilling\Interfaces\WidgetProviderInterface;

class Service implements InjectionAwareInterface, WidgetProviderInterface
{
    /** Must match manifest.json and the newest entry in README.md. */
    public const VERSION = '1.0.0';

    public const DEFAULT_API = 'https://api.talkieon.com';
    public const DEFAULT_SCRIPT = 'https://cdn.talkieon.com/widget.js';
    public const DASHBOARD_URL = 'https://app.talkieon.com/';

    /** The platform name the Talkieon dashboard knows this extension by. */
    public const PLATFORM = 'fossbilling';

    /** Seconds a started connect waits. Must match PLUGIN_CONNECT_TTL_MS. */
    public const CONNECT_TTL = 7200;

    /** Where FOSSBilling keeps this extension's settings (encrypted). */
    public const EXT = 'mod_talkieon';

    /** Must match the default storageKey in packages/widget/src/index.ts. */
    public const WIDGET_STORAGE_KEY = 'livechat-widget-open';

    /** Remembers which client the chat in this browser belongs to. */
    public const CLIENT_MARKER_KEY = 'talkieon-fossbilling-client';

    /** Session key for the result of a connect, shown once. */
    public const RESULT_KEY = 'talkieon_connect_result';

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    /**
     * Staff need access to this extension and Manage settings to change it or
     * connect an account.
     */
    public function getModulePermissions(): array
    {
        return [
            'manage_settings' => [],
        ];
    }

    /**
     * The chat goes at the end of every client area page, logged in or not.
     */
    public function getWidgets(): array
    {
        return [
            [
                'slot' => 'client.theme.body.end',
                'template' => 'mod_talkieon_chat',
            ],
        ];
    }

    public function install(): bool
    {
        return true;
    }

    /**
     * Uninstalling removes the saved settings, the identity secret included.
     */
    public function uninstall(): bool
    {
        $this->di['dbal']->delete('extension_meta', ['extension' => self::EXT]);
        $this->di['cache']->delete('config_' . self::EXT);

        return true;
    }

    /**
     * The saved settings, cleaned and ready to use.
     *
     * @return array{workspace_id: string, website_id: string, show_chat: bool, secret: string, secret_saved: bool, api_base_url: string, script_url: string}
     */
    public function settings(): array
    {
        $stored = $this->storedConfig();
        $get = static fn (string $key): string => isset($stored[$key]) && is_scalar($stored[$key]) ? (string) $stored[$key] : '';

        [$workspace, $website] = self::parseIds($get('workspace_id'), $get('website_id'));
        $secret = trim($get('identity_secret'));

        return [
            'workspace_id' => $workspace,
            'website_id' => $website,
            'show_chat' => !array_key_exists('show_chat', $stored) || self::isOn($stored['show_chat']),
            'secret' => self::isSecret($secret) ? $secret : '',
            'secret_saved' => $secret !== '',
            'api_base_url' => self::cleanUrl($get('api_base_url')),
            'script_url' => self::cleanUrl($get('script_url')),
        ];
    }

    /**
     * Saves the settings form. Only what the form sends is changed.
     *
     * @throws \FOSSBilling\InformationException when a value cannot be used
     */
    public function saveSettings(array $data): bool
    {
        $typed = trim((string) ($data['workspace_id'] ?? ''));
        [$workspace, $website] = self::parseIds($typed, (string) ($data['website_id'] ?? ''));
        if ($typed !== '' && $workspace === '') {
            throw new \FOSSBilling\InformationException('That is not a Workspace ID. Copy it from Install widget in your Talkieon dashboard.');
        }

        $changes = [
            'workspace_id' => $workspace,
            'website_id' => $website,
            'show_chat' => self::isOn($data['show_chat'] ?? '') ? '1' : '0',
        ];

        foreach (['api_base_url', 'script_url'] as $key) {
            $value = trim((string) ($data[$key] ?? ''));
            if ($value !== '' && self::cleanUrl($value) === '') {
                throw new \FOSSBilling\InformationException('Use an address that starts with https://.');
            }
            $changes[$key] = self::cleanUrl($value);
        }

        $secret = trim((string) ($data['identity_secret'] ?? ''));
        if ($secret !== '') {
            if (!self::isSecret($secret)) {
                throw new \FOSSBilling\InformationException('That is not an identity secret. Copy it again from Settings, AI actions, Customer identity verification in your Talkieon dashboard.');
            }
            $changes['identity_secret'] = strtolower($secret);
        } elseif (self::isOn($data['remove_identity_secret'] ?? '')) {
            $changes['identity_secret'] = '';
        }

        $this->writeConfig($changes);
        $this->di['session']->set(self::RESULT_KEY, 'saved');

        return true;
    }

    /**
     * What the client area page needs to show the chat, or null when it is
     * not shown. Never throws: a problem in the chat must not break the page.
     *
     * @return array{config: string, script: string, forget: string}|null
     */
    public function widgetData(): ?array
    {
        try {
            // The signed identity is only for the page itself, never for
            // FOSSBilling's HTTP API, where the same method is reachable.
            if ($this->isApiRequest()) {
                return null;
            }

            $settings = $this->settings();
            if (!$settings['show_chat'] || $settings['workspace_id'] === '') {
                return null;
            }

            $config = [
                'tenantId' => $settings['workspace_id'],
                'apiBaseUrl' => $settings['api_base_url'] !== '' ? $settings['api_base_url'] : self::DEFAULT_API,
                'trackPresence' => true,
            ];
            if ($settings['website_id'] !== '') {
                $config['propertyId'] = $settings['website_id'];
            }

            $marker = '';
            $email = $settings['secret'] !== '' ? $this->signedInClientEmail() : '';
            if ($email !== '') {
                // Must match verifyWidgetIdentity in apps/api/src/server.ts.
                $ts = (int) round(microtime(true) * 1000);
                $config['identity'] = [
                    'email' => $email,
                    'ts' => $ts,
                    'hash' => hash_hmac('sha256', $email . '|' . $ts, $settings['secret']),
                ];
                $marker = substr(hash_hmac('sha256', 'client-marker|' . $email, $settings['secret']), 0, 24);
            }

            $json = self::json($config);
            if ($json === '') {
                return null;
            }

            return [
                'config' => $json,
                'script' => $settings['script_url'] !== '' ? $settings['script_url'] : self::DEFAULT_SCRIPT,
                'forget' => $settings['secret'] !== '' ? self::forgetPreviousClientJs($marker) : '',
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The three status lines on the extension's page.
     *
     * @return array<string, array{0: string, 1: string}> label => [Bootstrap colour, HTML]
     */
    public function statusRows(array $settings): array
    {
        $dashboard = '<a href="' . self::DASHBOARD_URL . '" target="_blank" rel="noopener noreferrer">Talkieon dashboard</a>';

        if ($settings['workspace_id'] === '') {
            $chat = ['warning', 'Not connected yet, so your client area is not showing the chat.'];
        } elseif (!$settings['show_chat']) {
            $chat = ['info', 'Show the chat is off, so your client area is not showing the chat.'];
        } else {
            $chat = ['success', 'Live on every client area page. Answer chats from your ' . $dashboard . ' or the mobile app.'];
        }

        if ($settings['secret'] !== '') {
            $identity = ['success', 'On. Signed-in clients who have confirmed their email address are verified. To try it yourself, sign in as a client in a private window: while you are signed in to this admin area, your client area visits are left unverified.'];
            if (!$this->emailConfirmationRequired()) {
                $identity[1] .= ' New clients only confirm their email when Require email confirmation is on under Settings, Clients, so turn it on to verify them.';
            }
        } elseif ($settings['secret_saved']) {
            $identity = ['danger', 'The saved identity secret could not be read, so nobody is being verified. Paste it into the settings again.'];
        } else {
            $identity = ['info', 'Off. The chat works, but the AI cannot look up client accounts until you add an identity secret.'];
        }

        return ['Chat' => $chat, 'Signed-in clients' => $identity];
    }

    /**
     * Starts a connect and returns the dashboard address to send the admin to.
     */
    public function startConnect(bool $new): string
    {
        $code = bin2hex(random_bytes(16));
        $this->writeConfig([
            'connect_state' => (string) json_encode([
                'hash' => hash('sha256', $code),
                'admin' => $this->adminId(),
                'at' => time(),
            ]),
        ]);

        $query = [
            'pluginConnect' => self::PLATFORM,
            'pluginReturn' => $this->di['url']->adminLink('talkieon/connect'),
            'pluginState' => $code,
        ];
        $site = $this->siteHost();
        if ($site !== '') {
            $query['site'] = $site;
        }
        if ($new) {
            $query['pluginNew'] = '1';
        }

        return $this->dashboardUrl() . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Saves what the dashboard sent back, if the code is the one this admin
     * started with and it has not expired. The code works once.
     *
     * @return string 'connected' or 'expired'
     */
    public function finishConnect(string $workspace, string $website, string $code): string
    {
        $stored = $this->storedConfig();
        $saved = json_decode(isset($stored['connect_state']) && is_string($stored['connect_state']) ? $stored['connect_state'] : '', true);
        $now = time();
        if (
            !is_array($saved) || !isset($saved['hash'], $saved['admin'], $saved['at'])
            || preg_match('/^[a-f0-9]{32}$/', $code) !== 1
            || !hash_equals((string) $saved['hash'], hash('sha256', $code))
            || (int) $saved['admin'] !== $this->adminId()
            || $now - (int) $saved['at'] > self::CONNECT_TTL
            || (int) $saved['at'] > $now + 60
        ) {
            return 'expired';
        }

        $workspace = self::cleanId($workspace);
        if ($workspace === '') {
            return 'expired';
        }

        $this->writeConfig([
            'workspace_id' => $workspace,
            'website_id' => self::cleanId($website),
            'show_chat' => '1',
            'connect_state' => '',
        ]);

        return 'connected';
    }

    /**
     * The email to sign, or an empty string when nobody should be verified.
     *
     * Only an active client whose email address is confirmed is signed. The AI
     * looks customers up by this email, in FOSSBilling and in anything else
     * the workspace has connected, so an address nobody has proved must never
     * be vouched for. Nobody is signed while an admin is signed in to the same
     * browser, which is also how "Login as client" works, so an admin's visit
     * is never recorded as the client's own chat.
     *
     * Any failure here means "not verified", never an error on the page.
     */
    private function signedInClientEmail(): string
    {
        try {
            $auth = $this->di['auth'];
            if (!$auth->isClientLoggedIn() || $auth->isAdminLoggedIn()) {
                return '';
            }

            $client = $this->di['loggedin_client'];
            if (!$client || empty($client->email_approved)) {
                return '';
            }

            $email = trim((string) $client->email);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return '';
            }

            return mb_strtolower($email, 'UTF-8');
        } catch (\Throwable) {
            return '';
        }
    }

    private function emailConfirmationRequired(): bool
    {
        try {
            $config = $this->di['mod_config']('client');

            return !empty($config['require_email_confirmation']);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * True when this request came in through /api/, not a page.
     */
    private function isApiRequest(): bool
    {
        $request = $this->di['request'];
        $path = $request->attributes->get('_fossbilling_route_path');
        if (!is_string($path) || $path === '') {
            $url = $request->query->all()['_url'] ?? null;
            $path = is_string($url) ? $url : $request->getPathInfo();
        }

        return str_starts_with(strtolower('/' . ltrim($path, '/')), '/api/');
    }

    /**
     * Drops the chat left in this browser when the signed-in client has changed.
     *
     * A signed chat stays verified on the server for as long as the browser
     * keeps its session pointer, and the widget keeps that pointer after
     * logout. On a shared computer the next person would otherwise continue
     * the previous client's chat, with the AI still able to look up that
     * client's account. A visitor who chats first and signs in afterwards
     * keeps the chat: it was never verified, so there is nothing to protect.
     */
    private static function forgetPreviousClientJs(string $marker): string
    {
        return '(function(){try{var s=window.localStorage,k=' . self::json(self::CLIENT_MARKER_KEY)
            . ',w=' . self::json(self::WIDGET_STORAGE_KEY)
            . ',n=' . self::json($marker)
            . ',p=s.getItem(k);if(p&&p!==n){s.removeItem(w+":session");s.removeItem(w+":closed-session");s.removeItem(w+":outbox");}'
            . 'if(n){s.setItem(k,n);}else{s.removeItem(k);}}catch(e){}})();';
    }

    /**
     * The raw saved settings.
     */
    private function storedConfig(): array
    {
        $config = $this->di['mod_config']('talkieon');

        return is_array($config) ? $config : [];
    }

    /**
     * Merges changes into the saved settings. FOSSBilling encrypts them.
     */
    private function writeConfig(array $changes): void
    {
        $config = array_merge($this->storedConfig(), $changes);
        $config['ext'] = self::EXT;
        $this->di['mod_service']('Extension')->setConfig($config);
    }

    private function adminId(): int
    {
        $admin = $this->di['session']->get('admin');

        return is_array($admin) && isset($admin['id']) ? (int) $admin['id'] : 0;
    }

    /**
     * The client area's host, so sign-up starts with the right website.
     */
    private function siteHost(): string
    {
        $host = strtolower((string) parse_url(SYSTEM_URL, PHP_URL_HOST));

        return preg_match('/^[a-z0-9.-]{1,253}$/', $host) === 1 ? $host : '';
    }

    /**
     * The Talkieon dashboard. For a test against a local Talkieon, config.php
     * can point it elsewhere: 'talkieon_dashboard_url' => 'http://localhost:5173'.
     */
    private function dashboardUrl(): string
    {
        $url = self::cleanUrl((string) Config::getProperty('talkieon_dashboard_url', ''));

        return $url !== '' ? $url . '/' : self::DASHBOARD_URL;
    }

    /**
     * Picks the IDs out of a pasted install snippet, else keeps the typed IDs.
     * Customers often paste the whole snippet into Workspace ID.
     *
     * @return array{0: string, 1: string} the Workspace ID and the Website ID
     */
    public static function parseIds(string $workspace, string $website): array
    {
        $workspace = html_entity_decode($workspace, ENT_QUOTES, 'UTF-8');

        if (preg_match('/tenantId["\']?\s*:\s*["\']([^"\']+)["\']/', $workspace, $match)) {
            if (trim($website) === '' && preg_match('/propertyId["\']?\s*:\s*["\']([^"\']+)["\']/', $workspace, $property)) {
                $website = $property[1];
            }
            $workspace = $match[1];
        }

        return [self::cleanId($workspace), self::cleanId($website)];
    }

    /**
     * Letters, digits, dashes and underscores only, at most 100 of them.
     */
    public static function cleanId(string $value): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $value), 0, 100);
    }

    /**
     * An https URL, or nothing (empty means the default). Plain http is
     * accepted only for this computer (localhost, 127.0.0.1, [::1]), so the
     * extension can be tried against a Talkieon running on a developer's machine.
     */
    public static function cleanUrl(string $value): string
    {
        $value = trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
        if ($value === '' || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return '';
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($value, PHP_URL_HOST));
        $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
            return '';
        }

        return rtrim($value, '/');
    }

    /**
     * JSON that is safe inside a script tag, whatever the values contain.
     */
    public static function json(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return $json === false ? '' : $json;
    }

    /**
     * The identity secret from the Talkieon dashboard is 64 hex characters.
     */
    private static function isSecret(string $value): bool
    {
        return preg_match('/^[a-f0-9]{64}$/i', $value) === 1;
    }

    private static function isOn(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'on', 'yes', 'true'], true);
    }
}
