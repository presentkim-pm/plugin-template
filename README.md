# plugin-template

A template for [PocketMine-MP](https://github.com/pmmp/PocketMine-MP) plugins (axolotl-pm/PocketMine-MP) that use
**Composer libraries**. Libraries are used through Composer while you develop, and **bundled into the plugin `.phar`
with shaded (prefixed) namespaces** when you release - the same idea as Poggit's virion "infection", without Poggit.

## Start from the template

1. Click **Use this template** on GitHub.
2. Rename things (search for `pluginname` / `PluginName` / `plugin-name`):
   - `plugin.yml`: `name`, `main`, `src-namespace-prefix`, `version`, `description`
   - `composer.json`: `name`, `description`, the `autoload` namespace
   - `src/Main.php`: the `namespace`
3. `composer install`

Layout: `src-namespace-prefix` in `plugin.yml` equals your root namespace, so classes live directly in `src/`
(`kim\present\pluginname\Main` -> `src/Main.php`, `kim\present\pluginname\foo\Bar` -> `src/foo/Bar.php`). This is
exactly how PocketMine's plugin loader maps classes, and it is the PSR-4 mapping `"kim\\present\\pluginname\\": "src/"`
in `composer.json`, so development (Composer autoloader) and the phar (PocketMine's class loader) agree.

`composer.lock` **is committed** so that releases are reproducible. `vendor/` and `.releases/` are ignored.

## Static analysis

```bash
composer analyse
```

`phpstan.neon.dist` runs PHPStan at **level 9** with `phpstan-strict-rules`, the same level as axolotl-pm/PocketMine-MP.
It checks `src/`; add `tests` to its `paths` when the plugin has PHPUnit tests.

## Add a library

```bash
composer require presentkim/remove-plugin-data-folder
```

Use it with its normal namespace in your code. That is all - nothing to declare in `plugin.yml`.

```php
use kim\present\removeplugindatafolder\NoDataFolderPluginTrait;
```

(`.poggit.yml` and the `virions:` list are gone. Everything is driven by `composer.json` / `composer.lock`.)

## Build a release

Locally (needs the `composer install`ed project, PHP 8.3+, `phar.readonly=0`):

```bash
composer install
php -d phar.readonly=0 build/build-plugin.php            # or: composer build
# -> .releases/<name>_v<version>.phar
```

Options: `[projectDir]`, `--out <dir>` (default `.releases`), `--prefix <ns>` (full shade namespace, default
`<src-namespace-prefix>\libs`), `--server <package>` (repeatable, default `axolotl-pm/pocketmine-mp` and
`pocketmine/pocketmine-mp`), `--no-prune`, `--no-compress`.

On GitHub (workflows in `.github/workflows/`):

| file | trigger | does |
| --- | --- | --- |
| `ci.yml` | push to `main`, pull request | `composer install`, PHPStan (if `phpstan.neon.dist` exists), PHPUnit (if `phpunit.xml.dist` exists), builds the phar |
| `release.yml` | tag push | builds the phar and attaches it to the GitHub release of that tag |
| `build-plugin.yml` | `workflow_call` | the reusable build (inputs: `php-version` = `8.4`, `release` = `false`) |

The workflows call `presentkim-pm/plugin-template/.github/workflows/build-plugin.yml@main`, which checks the builder
out of this repository, so plugin repositories need no copy of it. After creating a plugin from the template you may
delete `build/`, `tests/builder/` and `.github/workflows/build-plugin.yml` from it (only `ci.yml`, `release.yml` are
needed), or keep them to build offline.

To release: bump `version` in `plugin.yml`, push a tag without a `v` prefix (`git tag 1.0.0 && git push --tags`). Create the GitHub release
yourself first if you want release notes - the workflow only uploads/updates the phar (and creates the release when it
does not exist).

## How shading works

`build/build-plugin.php` is a single PHP file (ext-phar and ext-tokenizer). `plugin.yml` is read with ext-yaml, the same
parser PocketMine-MP uses, when it is loaded, else with symfony/yaml from `vendor/` (a `require-dev` of this template).

1. **Which packages are bundled.** It reads `vendor/composer/installed.json` (so `composer install` must have run).
   Bundled = all **non-dev** packages, **minus** the server (`axolotl-pm/pocketmine-mp`, `pocketmine/pocketmine-mp`),
   minus everything the server depends on (transitive `require` closure, `replace` / `provide` included), minus
   platform requirements (`php`, `ext-*`, `lib-*`, `composer-*`). Put the server in `require-dev` (as this template
   does). It prints what is bundled and what is skipped, with the reason.
2. **Shade prefix.** `<root namespace>\libs` where the root namespace is `src-namespace-prefix` of `plugin.yml`, or the
   namespace of `main` when it is not set. Each PSR-4 (and namespaced PSR-0) namespace `Foo\Bar` of a bundled package
   becomes `<root>\libs\Foo\Bar`, e.g. `SOFe\AwaitGenerator` -> `kim\present\pluginname\libs\SOFe\AwaitGenerator`.
3. **Placement.** Library files are copied to the path PocketMine's loader expects for the shaded namespace:
   `src/libs/SOFe/AwaitGenerator/...` (with `src-namespace-prefix: kim\present\pluginname`; without the prefix:
   `src/kim/present/pluginname/libs/SOFe/AwaitGenerator/...`).
4. **Rewriting.** Every PHP file that goes into the phar (your `src/` and the libraries) is tokenized with
   `token_get_all` and rewritten: `namespace` declarations, `use` statements (also group use), qualified and fully
   qualified names, and string literals (`'a\b\C'`, `"a\\b\\C"`) that start with a bundled namespace (longest match,
   case-insensitive, namespace-boundary aware). `pocketmine\` and any other namespace are never touched.
5. **`autoload.files`.** PocketMine does not run Composer's autoload files and has no plugin bootstrap hook. The builder
   copies those files into the phar (their namespaces are shaded like everything else) and injects
   `require_once __DIR__ . '/libs/.../functions.php';` right after the `namespace` declaration of **your main class
   file**. The main class is loaded by PocketMine before anything of your plugin runs, so the functions exist from then
   on. Dependencies' files come first. Why this and not a `plugin.yml` hook or a generated bootstrap class: there is
   no such hook; the main file is the only file guaranteed to be loaded first, and it needs no change to your sources.
6. **Other files.** `plugin.yml`, `src/`, `resources/` and your `LICENSE` are copied as they are (php files rewritten).
   License files of bundled packages go to `licenses/<vendor>/<package>/`. The `resources/` directory of a bundled
   package is copied next to its shaded sources, at the place its package root has when seen from its code: a library
   whose PSR-4 directory is `src/kim/present/utils/toast/` and that reads `dirname(__DIR__, 5) . "/resources/pack"`
   finds its files in the phar just as it does in `vendor/`. If two libraries put a different file at the same path
   there, the build fails. Tests, `vendor/`, `composer.*`, `README`,
   `assets/` and dotfiles are not shipped.
7. **Checks and output.** Every generated PHP file is linted with the running PHP binary (`php -l`); any error fails the
   build. The phar (`<name>_v<version>.phar`, sorted file order, GZ-compressed when available, SHA256 signature) gets a
   PocketMine-style stub and metadata. When `presentkim/play-sound-utils` is bundled, its
   `tools/prune-vanilla-play-sounds-phar.php` runs on the phar automatically (`--no-prune` disables it) and the result
   is linted again.

## Tests of the builder

```bash
php tests/builder/run.php
```

Needs `composer`. Unit tests (shading, server closure with a crafted `installed.json`) plus end-to-end tests: it generates
a fixture plugin with fixture libraries (Composer path repositories, a fake server package), runs `composer install`
and the builder, then checks the phar content and executes the shaded code through a plain PSR-4 autoloader (no
PocketMine involved). Both layouts, with and without `src-namespace-prefix`, are covered.

## Limitations

- Only **PSR-4 / namespaced PSR-0 / `files`** autoloading is bundled. `classmap`-only packages and global (empty)
  namespaces cannot be shaded; the builder warns and ignores them. Of the non-PHP files of a library, only
  `resources/` and the files inside its autoload directories are bundled.
- Namespaces are rewritten textually per token, not by static analysis. Not handled: names that are only resolved at
  runtime from concatenated strings (`'Foo\\' . $name`), names relative to the current namespace that cross the
  bundled namespace boundary, group use whose prefix is *above* a bundled namespace (`use Vendor\{Pkg\Foo}` when only
  `Vendor\Pkg` is bundled), and namespaces inside comments / doc comments (harmless at runtime, but reflection-based
  annotation readers would see the old names).
- Strings: a string literal is rewritten when it contains a bundled namespace followed by `\Name`. A string that equals
  exactly a one-segment namespace (`'Vendor'`) is left alone.
- `autoload.files` are loaded when your **main class file** is loaded. Code running in a thread (AsyncTask / worker
  threads) where the main class is not loaded will not have those functions. A files-autoload that declares functions in
  the **global namespace** is not shaded and may conflict with another plugin bundling the same file.
- Two plugins that bundle the same library no longer conflict (different shaded namespaces) - but static state is then
  per plugin as well, and classes of a library cannot be passed between plugins.
- The server's dependencies are assumed to be provided by the server at runtime. If your plugin needs a newer version of
  one of them than the server ships, it cannot bundle it.
- `php -l` runs on the PHP version that runs the builder (PHP 8.4 in CI); libraries using syntax newer than that PHP
  fail the lint.
- Phar entry modification times are the build time, so the phar is not byte-for-byte reproducible (the file order,
  metadata with `SOURCE_DATE_EPOCH`, and content are deterministic).
- `plugin.yml` needs ext-yaml or symfony/yaml; the build stops with a clear message when neither is available. An
  unquoted `version: 1.0` is a number in YAML and becomes `1`, exactly as on the server, so quote versions. The file
  inside the phar is always the unmodified `plugin.yml`.
