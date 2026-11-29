<?php
/**
 * Fixture for Friday template $wpdb leaks.
 */

$wpdb->get_results('x');
