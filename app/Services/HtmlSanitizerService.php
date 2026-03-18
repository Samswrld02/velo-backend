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
            'div,span,'.
            'img[src|alt|title|class|style|width|height]'
        );
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true]);
        $config->set('HTML.TargetBlank', true);

        if ($disableCache) {
            $config->set('Cache.DefinitionImpl', null);
        } else {
            $config->set('Cache.SerializerPath', storage_path('framework/htmlpurifier'));
        }

        $this->purifier = new HTMLPurifier($config);
    }

    public function sanitize(string $html): string
    {
        return $this->purifier->purify($html);
    }
}
