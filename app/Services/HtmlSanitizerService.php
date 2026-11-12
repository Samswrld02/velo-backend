<?php

namespace App\Services;

use HTMLPurifier;
use HTMLPurifier_Config;

class HtmlSanitizerService
{
    private HTMLPurifier $purifier;

    public function __construct(bool $disableCache = false)
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed',
            'p,br,strong,em,u,s,'.
            'a[href|target|rel],'.
            'ul,ol,li,'.
            'h1,h2,h3,h4,h5,h6,'.
            'blockquote,pre,code,'.
            'table,thead,tbody,tr,th[colspan|rowspan],td[colspan|rowspan],'.
            'div,span[class|data-type|data-id|data-label],'.
            'img[src|alt|title|class|style|width|height]'
        );
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true]);
        $config->set('HTML.TargetBlank', true);
        $config->set('HTML.DefinitionID', 'velo-mentions');
        $config->set('HTML.DefinitionRev', 1);

        if ($disableCache) {
            $config->set('Cache.DefinitionImpl', null);
        } else {
            $cachePath = storage_path('framework/htmlpurifier');

            if (! is_dir($cachePath)) {
                mkdir($cachePath, 0775, true);
            }

            $config->set('Cache.SerializerPath', $cachePath);
        }

        $this->allowMentionAttributes($config);

        $this->purifier = new HTMLPurifier($config);
    }

    /**
     * Mentions from the rich text editor are stored as
     * <span class="mention" data-type="mention" data-id="{user id}" data-label="{name}">.
     */
    private function allowMentionAttributes(HTMLPurifier_Config $config): void
    {
        $definition = $config->maybeGetRawHTMLDefinition();

        if ($definition === null) {
            return;
        }

        $definition->addAttribute('span', 'data-type', 'Text');
        $definition->addAttribute('span', 'data-id', 'Text');
        $definition->addAttribute('span', 'data-label', 'Text');
    }

    public function sanitize(string $html): string
    {
        return $this->purifier->purify($html);
    }
}
