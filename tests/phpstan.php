<?php

// Larastan boots Testbench without Statamic's addon view discovery.
view()->addNamespace('statamic-storefront', __DIR__.'/../resources/views');
