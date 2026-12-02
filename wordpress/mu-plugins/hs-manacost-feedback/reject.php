<?php
/**
 * Upload refusal carrying the message for the visitor.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * A file the visitor must replace or remove; the message is shown in the form as is.
 */
final class HS_Feedback_Reject extends RuntimeException {}
