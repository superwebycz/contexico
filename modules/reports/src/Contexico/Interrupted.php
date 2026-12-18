<?php

namespace Reports\Contexico;

use RuntimeException;

/**
 * The worker was asked to stop while waiting; the job goes back to the queue.
 */
final class Interrupted extends RuntimeException {}
