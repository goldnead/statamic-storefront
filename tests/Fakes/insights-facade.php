<?php

// Loaded explicitly before boot, only when the optional Insights package is absent.

namespace Goldnead\StatamicInsights\Facades;

if (! class_exists('Goldnead\StatamicInsights\Facades\Insights')) {
    class Insights
    {
        public static ?object $root = null;

        public static function getFacadeRoot(): ?object
        {
            return static::$root;
        }
    }
}
