<?php

declare(strict_types=1);

/**
 * The extension's page in the admin area (Extensions, Talkieon Live Chat), and
 * the one-click connect.
 *
 * The connect buttons go through /talkieon/start, which opens the Talkieon
 * dashboard with pluginConnect=fossbilling. The dashboard signs the admin in
 * (or sends them to sign up first), asks which website the chat is for, and
 * comes back to /talkieon/connect with the Workspace ID and Website ID. That
 * return path is fixed: the fossbilling entry in
 * packages/shared/src/plugin-connect.ts only sends people back to it.
 *
 * @license Apache-2.0
 */

namespace Box\Mod\Talkieon\Controller;

use Box\Mod\Talkieon\Service;

class Admin implements \FOSSBilling\InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function fetchNavigation(): array
    {
        return [
            'subpages' => [
                [
                    'location' => 'extensions',
                    'label' => 'Talkieon Live Chat',
                    'index' => 2100,
                    'uri' => $this->di['url']->adminLink('talkieon'),
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\Box_App &$app): void
    {
        $app->get('/talkieon', 'get_index', [], static::class);
        $app->get('/talkieon/start', 'get_start', [], static::class);
        $app->get('/talkieon/connect', 'get_connect', [], static::class);
    }

    public function get_index(\Box_App $app): string
    {
        $this->di['is_admin_logged'];
        $service = $this->service();
        $settings = $service->settings();

        $session = $this->di['session'];
        $result = $session->get(Service::RESULT_KEY);
        $session->delete(Service::RESULT_KEY);

        return $app->render('mod_talkieon_index', [
            'talkieon' => [
                'settings' => $settings,
                'status' => $service->statusRows($settings),
                'result' => is_string($result) ? $result : '',
                'may_manage' => $this->mayManage(),
                'dashboard_url' => Service::DASHBOARD_URL,
                'version' => Service::VERSION,
            ],
        ]);
    }

    /**
     * A connect button. The link carries the admin's CSRF token, so another
     * site cannot start a connect for them.
     */
    public function get_start(\Box_App $app)
    {
        $this->di['is_admin_logged'];
        $request = $this->di['request'];
        $token = $request->query->all()['CSRFToken'] ?? null;
        $expected = $this->di['session']->get('csrf_token');
        if (!is_string($token) || !is_string($expected) || $expected === '' || !hash_equals($expected, $token)) {
            throw new \FOSSBilling\InformationException('That link has expired. Open Talkieon Live Chat again and click the button there.', null, 403);
        }
        if (!$this->mayManage()) {
            throw new \FOSSBilling\InformationException('Only staff who may manage the Talkieon Live Chat settings can connect it.', null, 403);
        }

        return $app->redirectUrl($this->service()->startConnect(($request->query->all()['new'] ?? '') === '1'));
    }

    /**
     * The dashboard coming back. A signed-out admin is sent to the login page
     * first and comes back here afterwards. Nothing is saved unless the
     * one-time code matches the one this admin started with.
     */
    public function get_connect(\Box_App $app)
    {
        $this->di['is_admin_logged'];
        $query = $this->di['request']->query->all();
        $read = static fn (string $key): string => isset($query[$key]) && is_string($query[$key]) ? substr($query[$key], 0, 200) : '';

        $result = 'expired';
        if ($this->mayManage()) {
            $result = $this->service()->finishConnect($read('talkieon_workspace'), $read('talkieon_website'), $read('talkieon_state'));
        }
        $this->di['session']->set(Service::RESULT_KEY, $result);

        return $app->redirectUrl($this->di['url']->adminLink('talkieon'));
    }

    private function mayManage(): bool
    {
        try {
            $this->di['mod_service']('Extension')->hasManagePermission('talkieon');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function service(): Service
    {
        return $this->di['mod_service']('talkieon');
    }
}
