<?php

declare(strict_types=1);

/**
 * @license Apache-2.0
 */

namespace Box\Mod\Talkieon\Api;

class Guest extends \FOSSBilling\Api\AbstractApi
{
    /**
     * What the client area needs to show the chat: the widget's settings as
     * JSON, the script address and, when clients are verified, a script that
     * forgets the previous client's chat. Null when the chat is not shown.
     *
     * Used by templates/client/widgets/mod_talkieon_chat.html.twig. Called
     * over /api/ it always returns null, so a signed identity only ever goes
     * into a page.
     *
     * @return array{config: string, script: string, forget: string}|null
     */
    public function widget($data = []): ?array
    {
        return $this->getService()->widgetData();
    }
}
