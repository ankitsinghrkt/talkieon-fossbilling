<?php

declare(strict_types=1);

/**
 * @license Apache-2.0
 */

namespace Box\Mod\Talkieon\Api;

class Admin extends \FOSSBilling\Api\AbstractApi
{
    /**
     * Saves the settings form on the extension's page. A pasted install
     * snippet is cut down to the IDs. Leaving the identity secret empty keeps
     * the saved one.
     *
     * @optional string $workspace_id
     * @optional string $website_id
     * @optional bool $show_chat
     * @optional string $identity_secret
     * @optional bool $remove_identity_secret
     * @optional string $api_base_url
     * @optional string $script_url
     *
     * @throws \FOSSBilling\InformationException
     */
    public function save_settings($data): bool
    {
        // FOSSBilling's API only checks that the staff member may open this
        // module. Saving also needs its Manage settings permission, because
        // these settings decide which script runs on every client area page
        // and where signed-in clients' emails are sent. Checked here first,
        // as the core modules do, and again by Extension's setConfig.
        $this->di['mod_service']('Extension')->hasManagePermission('talkieon');

        return $this->getService()->saveSettings(is_array($data) ? $data : []);
    }
}
