/*
 * Aliases that PHP 8.6 removed from its C API (php-src UPGRADING.INTERNALS),
 * restored for PECL extensions that have no PHP 8.6 release yet.
 *
 * The Dockerfile force-includes this header (`-include`) only while it builds
 * rdkafka and protobuf. Drop it once both have a release that builds on
 * PHP 8.6 and installs reliably; docs/versions.md records the state of upstream.
 */
#ifndef GM_PHP86_COMPAT_H
#define GM_PHP86_COMPAT_H

#include <stddef.h>

#define XtOffsetOf(s_type, field) offsetof(s_type, field)
#define zval_dtor(zvalue) zval_ptr_dtor_nogc(zvalue)
#define EMPTY_SWITCH_DEFAULT_CASE() default: ZEND_UNREACHABLE(); break;

#endif
