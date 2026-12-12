<?php

/**
 * English UI text. Keys are grouped by page or feature.
 * Placeholders use {name} and are filled in by Translator::get().
 */

declare(strict_types=1);

return [
    // Layout
    'layout.skip_to_content' => 'Skip to content',
    'layout.powered_by' => 'Powered by Kneppetelt',
    'layout.source_code' => 'Source code',
    'layout.theme' => 'Theme',
    'layout.theme_auto' => 'System default',

    // Home
    'home.title' => 'Welcome to {product}',
    'home.intro' => 'Secure file sharing and receiving.',
    'home.coming_soon' => 'Sign-in and file sharing are not available yet.',

    // Errors
    'error.back_home' => 'Go to the start page',
    'error.403.title' => 'Access denied',
    'error.403.message' => 'You do not have permission to open this page.',
    'error.404.title' => 'Page not found',
    'error.404.message' => 'This page does not exist, or the link has expired.',
    'error.405.title' => 'Not allowed',
    'error.405.message' => 'This page cannot be used that way.',
    'error.500.title' => 'Something went wrong',
    'error.500.message' => 'An unexpected error occurred. Please try again later.',
    'error.503.title' => 'Temporarily unavailable',
    'error.503.message' => 'The service is being updated. Please try again in a few minutes.',
];
