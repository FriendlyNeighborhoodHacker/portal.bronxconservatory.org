<?php
declare(strict_types=1);

/**
 * The few kinds of refusal a caller needs to tell apart. The management
 * classes throw them; the web pages show the message like any other error
 * (each extends the class that was thrown before, so every existing catch
 * still catches it), and the API (www/api/) turns the class into an error
 * code: forbidden, not_found, conflict.
 */

/** The user may not do this: not signed in, not an admin, not connected to the lesson or student. */
class ForbiddenException extends RuntimeException {}

/** The record asked for does not exist. */
class NotFoundException extends InvalidArgumentException {}

/**
 * The write was refused because of what is already there: the teacher's slot
 * is taken, or the charges changed since they were previewed. Look again and
 * retry. (Extends InvalidArgumentException because slot clashes were thrown
 * as one before, and callers that skip a clashing row catch that.)
 */
class ConflictException extends InvalidArgumentException {}
