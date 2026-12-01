<?php
namespace verbb\navigation\events;

// Deprecated in 4.0.0. Composer loads this file for the Navigation 3 class name, so code that names it
// before Navigation initialises (such as a bootstrap module's init()) still resolves. LegacyBootstrap
// registers the same alias once the plugin loads.
if (!class_exists('verbb\\navigation\\events\\NavEvent', false)) {
    class_alias(MenuEvent::class, 'verbb\\navigation\\events\\NavEvent');
}
