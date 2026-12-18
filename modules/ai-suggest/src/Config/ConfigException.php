<?php

namespace AiSuggest\Config;

use RuntimeException;

/**
 * The module refuses to start; the message says what to set. Never contains a secret value.
 */
final class ConfigException extends RuntimeException {}
