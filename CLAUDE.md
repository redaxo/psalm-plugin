# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

- `vendor/bin/psalm` – static analysis of the plugin itself
- `vendor/bin/php-cs-fixer fix` – code style (REDAXO 5 ruleset via `redaxo/php-cs-fixer-config`)

There is no test suite. To check a change, copy `src/` into `vendor/redaxo/psalm-plugin/src/` of a REDAXO checkout and run Psalm there (with a temporary test file for the cases).

## What the plugin does

Four hook classes in `src/Provider/`, registered in `src/Plugin.php`:

**`RexTypeReturnProvider`** infers precise return types for REDAXO's type-casting APIs from their literal arguments:

- Functions `rex_get`, `rex_post`, … `rex_env` and the corresponding `rex_request::get()` etc. (type = 2nd arg, default = 3rd)
- `rex_request::arrayKeyCast()` (type = 3rd arg, default = 4th)
- `rex_type::cast()` (type = 2nd arg)

Type argument forms: scalar string (`'int'`, `'array[string]'`) or nested array spec (`[['key', 'type', default], …]` → `TKeyedArray`). Anything non-literal falls back to `mixed`.

Default value semantics (mirror REDAXO runtime behaviour):
- `null` → adds `null` to the type
- `''` → gets cast to the requested type, so no change
- any other default → returned uncast when the key is missing, so its inferred type is unioned in

**`ExceptionMessageTaintProvider`**: Psalm 7 treats `Throwable::getMessage()` as a taint source. If an exception's constructor declares `@psalm-taint-sink html $message`, the message was already checked when the exception was created, so the html taint is removed from `getMessage()`.

**`ExtensionPointSubjectTaintProvider`**: the subject returned by `rex_extension::registerPoint()` / `Extension::dispatch()` is held by a property shared by all extension points, so every subject would taint every result. For calls with `new …(…)` or `$ep = new …(…)` as argument, the result gets only the taints of the subject given to that constructor; for subclasses the subject parameter is resolved by following their `parent::__construct()` calls. Anything it can't resolve keeps Psalm's default behaviour.

**`SqlWhereTaintProvider`**: `rex_sql::setWhere()` / `Sql::setWhere()` binds the values of an array as parameters, so the sql taints are removed from an array argument. String conditions stay tracked.

## Compatibility constraints

- Must handle **both REDAXO 5** (`rex_type`, `rex_request`) **and REDAXO 6** namespaced classes (`Redaxo\Core\Util\Type`, `Redaxo\Core\Http\Request`). Only REDAXO 5 is in `require-dev`, so the R6 classes are suppressed as `UndefinedClass` in `psalm.xml`.
