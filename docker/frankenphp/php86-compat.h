/* C API aliases removed in PHP 8.6, for extensions that still use them. */
#ifndef GM_PHP86_COMPAT_H
#define GM_PHP86_COMPAT_H

#include <stddef.h>

#define XtOffsetOf(s_type, field) offsetof(s_type, field)
#define zval_dtor(zvalue) zval_ptr_dtor_nogc(zvalue)
#define EMPTY_SWITCH_DEFAULT_CASE() default: ZEND_UNREACHABLE(); break;

#endif
