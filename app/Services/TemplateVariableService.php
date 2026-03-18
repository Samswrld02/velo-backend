<?php

namespace App\Services;

class TemplateVariableService
{
    /**
     * Replace {variable} placeholders in a template string.
     *
     * @param  array<string, string>  $variables
     */
    public function substitute(string $template, array $variables): string
    {
        foreach ($variables as $key => $value) {
            $template = str_replace('{'.$key.'}', $value ?? '', $template);
        }

        return $template;
    }
}
