<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Exception;

use Throwable;

/**
 * Marker interface for every exception type defined by this package.
 *
 * It lets a consumer catch package-defined exception types with a single type:
 *
 *     catch (PhpPersistenceExceptionInterface $e) { ... }
 *
 * The marker identifies the exception family by the thrown object's type, not
 * the provenance of a throw. An external Throwable that the package propagates
 * unchanged, such as {@see \PDOException}, generally does not implement it. An
 * external object that happens to be of one of the package's own exception
 * types, for example one a Host handler throws from inside a callback, is still
 * an external failure that keeps its identity, including the marker its type
 * carries.
 *
 * The marker does not cover every refusal or failure a package entry point can
 * throw. Native engine errors and the native LogicException that the deprecated
 * attempt facades retain for a repeated or reentrant use are not marker
 * exceptions. A consumer who must catch every failure, package-owned or not,
 * catches Throwable. See the Package Reference exceptions section and the README
 * for the full table.
 */
interface PhpPersistenceExceptionInterface extends Throwable {}
