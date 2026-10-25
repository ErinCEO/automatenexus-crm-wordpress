<?php
/**
 * Deleting the plugin: the CRM is told (the site's key stops working), then
 * the plugin's options, tables, scheduled jobs and the notes it kept on
 * orders, products and accounts are removed. What is in the CRM stays there.
 *
 * @package AutomateNexus\CRM
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-endpoints.php';
require_once __DIR__ . '/includes/class-uninstaller.php';

AutomateNexus\CRM\Uninstaller::run();
