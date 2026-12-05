<?php

/**
 * Self-test of build/build-plugin.php. No PHPUnit needed:
 *
 *   php tests/builder/run.php
 *
 * 1. unit tests: namespace shading and the server-closure logic (with a crafted installed.json)
 * 2. end-to-end: generates fixture plugins + libraries (Composer path repositories), runs "composer install" and the
 *    builder, opens the phar and runs the shaded code through a plain PSR-4 autoloader (no PocketMine involved).
 *
 * Needs the "composer" executable for the end-to-end part (it is skipped with a notice when composer is missing).
 */

declare(strict_types=1);

namespace presentkim\pluginbuilder\tests;

use Phar;
use RecursiveIteratorIterator;

use function presentkim\pluginbuilder\lintFiles;
use function presentkim\pluginbuilder\resolveBundle;
use function presentkim\pluginbuilder\injectRequires;
use function presentkim\pluginbuilder\orderByDependency;
use function presentkim\pluginbuilder\readPluginYml;
use presentkim\pluginbuilder\BuildException;
use function presentkim\pluginbuilder\relativePath;
use presentkim\pluginbuilder\Shader;

const BUILDER = __DIR__ . "/../../build/build-plugin.php";
define("PLUGIN_BUILDER_AS_LIBRARY", true);
require BUILDER;

$failures = 0;
$checks = 0;

function check(bool $condition, string $label, string $detail = "") : void{
    global $failures, $checks;
    ++$checks;
    if($condition){
        echo "  ok   $label\n";
    }else{
        ++$failures;
        echo "  FAIL $label" . ($detail !== "" ? "\n       $detail" : "") . "\n";
    }
}

function same(mixed $expected, mixed $actual, string $label) : void{
    check($expected === $actual, $label, "expected " . var_export($expected, true) . "\n       actual   " . var_export($actual, true));
}

function section(string $title) : void{
    echo "\n== $title\n";
}

function write(string $path, string $contents) : void{
    if(!is_dir(dirname($path))){
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $contents);
}

function run(array $command, ?string $cwd = null, array $env = []) : array{
    $process = proc_open($command, [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes, $cwd, $env === [] ? null : array_merge(getenv(), $env));
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    return [proc_close($process), (string) $stdout, (string) $stderr];
}

// ---------------------------------------------------------------------------------------------------------------------
section("Shader: namespace rewriting");

$shader = new Shader([
    "kim\\present\\lib" => "my\\plugin\\libs\\kim\\present\\lib",
    "kim\\present\\lib\\inner" => "my\\plugin\\libs\\kim\\present\\lib\\inner",
    "Vendor" => "my\\plugin\\libs\\Vendor",
]);
$source = <<<'SRC'
<?php
namespace kim\present\lib\sub;
namespace Vendor;
use kim\present\lib\Foo;
use kim\present\lib\{Bar, Baz\Qux};
use Vendor\{A, B};
use function kim\present\lib\helper;
use pocketmine\plugin\PluginBase;
use kim\present\other\Thing;
new \kim\present\lib\Foo();
Foo::class;
$a = 'kim\present\lib\Foo';
$b = "kim\\present\\lib\\Foo";
$c = 'kim\\present\\lib\\inner\\Deep';
$d = '\kim\present\lib\Foo';
$e = 'prefix\kim\present\lib\Foo';
$f = 'Vendor';
$g = 'Vendor\Thing';
$h = "kim\\present\\lib\\{$x}";
$i = 'kim\present\libx\Foo';
$j = 'namespace kim\present\lib';
// kim\present\lib\Foo in a comment
SRC;
$result = $shader->rewrite($source);
$expect = static fn(string $needle) => str_contains($result, $needle);
check($expect("namespace my\\plugin\\libs\\kim\\present\\lib\\sub;"), "namespace declaration");
check($expect("namespace my\\plugin\\libs\\Vendor;"), "single segment namespace declaration");
check($expect("use my\\plugin\\libs\\kim\\present\\lib\\Foo;"), "use statement");
check($expect("use my\\plugin\\libs\\kim\\present\\lib\\{Bar, Baz\\Qux};"), "group use");
check($expect("use my\\plugin\\libs\\Vendor\\{A, B};"), "group use with single segment namespace");
check($expect("use function my\\plugin\\libs\\kim\\present\\lib\\helper;"), "use function");
check($expect("use pocketmine\\plugin\\PluginBase;"), "server namespace untouched");
check($expect("use kim\\present\\other\\Thing;"), "unrelated namespace sharing a parent untouched");
check($expect("new \\my\\plugin\\libs\\kim\\present\\lib\\Foo()"), "fully qualified name keeps leading backslash");
check($expect("\$a = 'my\\plugin\\libs\\kim\\present\\lib\\Foo';"), "single quoted string literal");
check($expect('$b = "my\\\\plugin\\\\libs\\\\kim\\\\present\\\\lib\\\\Foo";'), "double quoted string literal with escaped backslashes");
check($expect("\$c = 'my\\\\plugin\\\\libs\\\\kim\\\\present\\\\lib\\\\inner\\\\Deep';"), "longest prefix wins, escaped style preserved");
check($expect("\$d = '\\my\\plugin\\libs\\kim\\present\\lib\\Foo';"), "string with leading backslash");
check($expect("\$e = 'prefix\\kim\\present\\lib\\Foo';"), "string where the namespace is only a suffix is untouched");
check($expect("\$f = 'Vendor';"), "lone single segment word in a string is untouched");
check($expect("\$g = 'my\\plugin\\libs\\Vendor\\Thing';"), "single segment namespace followed by class in a string");
check($expect("\$i = 'kim\\present\\libx\\Foo';"), "namespace boundary respected");
check($expect("// kim\\present\\lib\\Foo in a comment"), "comments untouched");
check(preg_match('/^<\?php/', $result) === 1 && substr_count($result, "\n") === substr_count($source, "\n"), "line count preserved");

$injected = injectRequires("<?php\n\ndeclare(strict_types=1);\n\nnamespace a\\b;\n\nuse X\\Y;\n\nclass Main{}\n", ["libs/f.php", "../x/g.php"]);
check(str_contains($injected, "namespace a\\b; /* shaded library bootstrap */\n\nrequire_once __DIR__ . '/libs/f.php';\n\nrequire_once __DIR__ . '/../x/g.php';\n\nuse X\\Y;"), "require_once injected after the namespace declaration");
same("libs/f.php", relativePath("src", "src/libs/f.php"), "relativePath below");
same("../a/b.php", relativePath("src/x", "src/a/b.php"), "relativePath sideways");

// ---------------------------------------------------------------------------------------------------------------------
section("plugin.yml and orderByDependency");

$ymlDir = sys_get_temp_dir() . "/plugin-builder-yml-" . getmypid();
@mkdir($ymlDir, 0777, true);
file_put_contents($ymlDir . "/plugin.yml", "name: \"A B\" # c\nmain: a\\b\\C\nversion: \"1.0\"\nsrc-namespace-prefix: a\\b\\\ncommands:\n  foo:\n    aliases: [f]\n");
$yml = readPluginYml($ymlDir);
same(["A B", "a\\b\\C", "1.0", "a\\b", ["f"]], [$yml["name"], $yml["main"], $yml["version"], $yml["src-namespace-prefix"], $yml["commands"]["foo"]["aliases"] ?? null], "plugin.yml read with nested mappings");
file_put_contents($ymlDir . "/plugin.yml", "name: [unclosed\n");
try{
    readPluginYml($ymlDir);
    check(false, "invalid plugin.yml fails");
}catch(BuildException){
    check(true, "invalid plugin.yml fails");
}
unlink($ymlDir . "/plugin.yml");
rmdir($ymlDir);

same(["b", "c", "a", "d"], orderByDependency(["a", "b", "c", "d"], ["a" => ["require" => ["c" => "*", "b" => "*"]], "d" => ["require" => ["b" => "*"]]]), "dependencies first, ties alphabetical");
same(["b", "a"], orderByDependency(["a", "b"], ["a" => ["require" => ["b" => "*"]], "b" => ["require" => ["a" => "*"]]]), "cycle lists every name once");
same(["impl", "a"], orderByDependency(["a", "impl"], ["a" => ["require" => ["api" => "*"]], "impl" => ["provide" => ["api" => "1.0"]]]), "requirement satisfied through provide");

// ---------------------------------------------------------------------------------------------------------------------
section("resolveBundle: server closure with a crafted installed.json");

$pkg = static fn(string $name, array $require = [], array $extra = []) => ["name" => $name, "require" => $require + ["php" => "^8.4", "ext-json" => "*"]] + $extra;
$packages = [];
foreach([
    $pkg("axolotl-pm/pocketmine-mp", ["pocketmine/log" => "^0.4", "symfony/polyfill" => "*", "pocketmine/pocketmine-mp-api" => "*"], ["provide" => ["pocketmine/pocketmine-mp" => "5.51.0"], "replace" => ["pocketmine/replaced" => "self.version"]]),
    $pkg("pocketmine/log", ["pocketmine/thread" => "*"]),
    $pkg("pocketmine/thread"),
    $pkg("symfony/polyfill"),
    $pkg("pocketmine/replaced"),
    $pkg("presentkim/await-sleep", ["pocketmine/pocketmine-mp" => "^5.0", "sof3/await-generator" => "^3.6"]),
    $pkg("sof3/await-generator", ["pocketmine/log" => "*"]),
    $pkg("presentkim/play-sound-utils", ["pocketmine/pocketmine-mp" => "^5.0"]),
    $pkg("presentkim/shared", ["symfony/polyfill" => "*"]),
    $pkg("phpunit/phpunit"),
    $pkg("phpunit/dep"),
] as $p){
    $packages[$p["name"]] = $p;
}
$dev = array_fill_keys(["axolotl-pm/pocketmine-mp", "phpunit/phpunit", "phpunit/dep", "pocketmine/thread"], true);
$r = resolveBundle($packages, $dev, ["axolotl-pm/pocketmine-mp", "pocketmine/pocketmine-mp"]);
same(["axolotl-pm/pocketmine-mp"], $r["serverFound"], "server detected");
same(["sof3/await-generator", "presentkim/await-sleep", "presentkim/play-sound-utils", "presentkim/shared"], $r["bundled"], "bundled set, dependencies first");
same("server", $r["skipped"]["axolotl-pm/pocketmine-mp"], "server itself skipped");
check(str_starts_with($r["skipped"]["pocketmine/log"], "dependency of the server"), "transitive server dependency skipped (even though a bundled lib requires it)");
check(str_starts_with($r["skipped"]["symfony/polyfill"], "dependency of the server"), "shared dependency skipped (also required by presentkim/shared)");
same("provided or replaced by the server", $r["skipped"]["pocketmine/replaced"], "replace entry of the server skipped");
same("dev-only", $r["skipped"]["phpunit/phpunit"], "dev package skipped");
$r2 = resolveBundle($packages, $dev, ["nonexistent/server"]);
same([], $r2["serverFound"], "no server installed is reported");

// ---------------------------------------------------------------------------------------------------------------------
section("End-to-end: fixture plugin + libraries through composer");

$composerPath = trim((string) shell_exec("command -v composer"));
if($composerPath === ""){
    echo "  SKIP composer executable not found, end-to-end tests are skipped\n";
    finish();
}

$work = sys_get_temp_dir() . "/plugin-builder-test-" . getmypid();
removeTree($work);
register_shutdown_function(static fn() => removeTree($GLOBALS["work"]));
$composerEnv = ["COMPOSER_ALLOW_SUPERUSER" => "1", "COMPOSER_NO_INTERACTION" => "1", "COMPOSER_HOME" => $work . "/.composer-home"];

function removeTree(string $dir) : void{
    if(!file_exists($dir) && !is_link($dir)){
        return;
    }
    if(is_link($dir) || is_file($dir)){
        unlink($dir);
        return;
    }
    foreach(scandir($dir) as $entry){
        if($entry !== "." && $entry !== ".."){
            removeTree($dir . "/" . $entry);
        }
    }
    rmdir($dir);
}

function finish() : never{
    global $failures, $checks;
    echo "\n" . ($failures === 0 ? "ALL $checks CHECKS PASSED" : "$failures of $checks CHECKS FAILED") . "\n";
    exit($failures === 0 ? 0 : 1);
}

function composerJson(string $name, array $extra) : string{
    return json_encode(["name" => $name, "version" => "1.2.3"] + $extra, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

/** Creates the fixture libraries (shared by both fixture plugins) */
function createLibraries(string $root) : void{
    write("$root/dep/composer.json", composerJson("acme/fixture-dep", [
        "require" => ["php" => ">=8.3"],
        "autoload" => ["psr-4" => ["acme\\fixturedep\\" => "src/"]],
    ]));
    write("$root/dep/src/Decorator.php", "<?php\ndeclare(strict_types=1);\nnamespace acme\\fixturedep;\nfinal class Decorator{\n    public static function wrap(string \$s) : string{\n        return '[' . \$s . ']';\n    }\n}\n");

    write("$root/lib/composer.json", composerJson("acme/fixture-lib", [
        "require" => ["php" => ">=8.3", "pocketmine/pocketmine-mp" => "^5.0", "acme/fixture-dep" => "*"],
        "autoload" => ["psr-4" => ["acme\\fixturelib\\" => "src/"], "files" => ["src/functions.php"]],
    ]));
    write("$root/lib/LICENSE", "MIT fixture license\n");
    // resources/ of a library are read relative to its source directory, like toast-utils does with its pack
    write("$root/lib/resources/pack/data.txt", "res:ok\n");
    write("$root/lib/src/Resource.php", "<?php\ndeclare(strict_types=1);\nnamespace acme\\fixturelib;\nfinal class Resource{\n    public static function read() : string{\n        return trim((string) @file_get_contents(dirname(__DIR__) . '/resources/pack/data.txt'));\n    }\n}\n");
    write("$root/lib/src/functions.php", "<?php\ndeclare(strict_types=1);\nnamespace acme\\fixturelib;\nfunction greet_fn() : string{\n    return 'fn:' . __FUNCTION__;\n}\n");
    write("$root/lib/src/sub/Thing.php", "<?php\ndeclare(strict_types=1);\nnamespace acme\\fixturelib\\sub;\nfinal class Thing{\n    public function name() : string{\n        return 'thing';\n    }\n}\n");
    write("$root/lib/src/Greeter.php", <<<'PHP'
<?php
declare(strict_types=1);

namespace acme\fixturelib;

use acme\fixturedep\Decorator;
use acme\fixturelib\sub\Thing;
use pocketmine\plugin\PluginBase;

final class Greeter{
    public const SELF = 'acme\fixturelib\Greeter';
    public const SELF_DQ = "acme\\fixturelib\\Greeter";

    public static function greet(string $name) : string{
        $thing = new \acme\fixturelib\sub\Thing();
        return implode('|', [
            Decorator::wrap("Hello $name"),
            $thing->name(),
            self::class,
            PluginBase::class,
            greet_fn(),
            class_exists(self::SELF) ? 'literal-ok' : 'literal-broken',
            class_exists(self::SELF_DQ) ? 'literal2-ok' : 'literal2-broken',
        ]);
    }
}

PHP);

    write("$root/serverdep/composer.json", composerJson("acme/server-dep", [
        "require" => ["php" => ">=8.3"],
        "autoload" => ["psr-4" => ["acme\\serverdep\\" => "src/"]],
    ]));
    write("$root/serverdep/src/Util.php", "<?php\nnamespace acme\\serverdep;\nfinal class Util{\n}\n");

    // stands in for the real server: it provides pocketmine/pocketmine-mp and has a dependency of its own
    write("$root/server/composer.json", composerJson("axolotl-pm/pocketmine-mp", [
        "require" => ["php" => ">=8.3", "acme/server-dep" => "*"],
        "provide" => ["pocketmine/pocketmine-mp" => "5.51.0"],
        "autoload" => ["psr-4" => ["pocketmine\\" => "src/"]],
    ]));
    write("$root/server/src/plugin/PluginBase.php", "<?php\nnamespace pocketmine\\plugin;\nabstract class PluginBase{\n}\n");
}

/** @return string directory of the fixture plugin */
function createPlugin(string $root, string $dir, bool $withPrefix) : string{
    $repositories = [["packagist.org" => false]];
    foreach(["dep", "lib", "serverdep", "server"] as $library){
        $repositories[] = ["type" => "path", "url" => "$root/$library", "options" => ["symlink" => false]];
    }
    $plugin = "$root/$dir";
    write("$plugin/composer.json", json_encode([
        "name" => "acme/fixture-plugin",
        "type" => "project",
        "minimum-stability" => "dev",
        "repositories" => $repositories,
        "require" => ["acme/fixture-lib" => "*", "acme/server-dep" => "*"],
        "require-dev" => ["axolotl-pm/pocketmine-mp" => "*"],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    write("$plugin/plugin.yml", "---\nname: Fixture Plugin\nmain: acme\\fixtureplugin\\Main\nversion: 2.0.0\napi: [ 5.0.0 ]\nauthor: tester\n"
        . ($withPrefix ? "src-namespace-prefix: acme\\fixtureplugin\n" : "") . "...\n");
    write("$plugin/LICENSE", "plugin license\n");
    write("$plugin/resources/config.yml", "key: value\n");
    write("$plugin/tests/NotShipped.php", "<?php\n");
    $mainPath = $withPrefix ? "$plugin/src/Main.php" : "$plugin/src/acme/fixtureplugin/Main.php";
    write($mainPath, <<<'PHP'
<?php

declare(strict_types=1);

namespace acme\fixtureplugin;

use acme\fixturelib\Greeter;
use acme\fixturelib\{sub\Thing};
use function acme\fixturelib\greet_fn;

final class Main{
    public function run() : string{
        return implode('#', [
            Greeter::greet('x'),
            greet_fn(),
            (new Thing())->name(),
            \acme\fixturelib\Greeter::SELF,
            \pocketmine\plugin\PluginBase::class,
            \acme\fixturelib\Resource::read(),
        ]);
    }
}

PHP);
    return $plugin;
}

createLibraries($work);

foreach([true, false] as $withPrefix){
    $label = $withPrefix ? "with src-namespace-prefix" : "without src-namespace-prefix";
    section("Fixture $label");
    $plugin = createPlugin($work, $withPrefix ? "plugin-prefix" : "plugin-nested", $withPrefix);

    [$code, $stdout, $stderr] = run([PHP_BINARY, "-d", "phar.readonly=0", BUILDER, $plugin], null);
    check($code === 1 && str_contains($stderr, "composer install"), "builder refuses to run before composer install", $stderr);

    [$code, $stdout, $stderr] = run(["composer", "install", "--no-interaction", "--no-progress", "--ignore-platform-req=ext-*", "--ignore-platform-req=php", "--working-dir=$plugin"], null, $composerEnv);
    if($code !== 0){
        check(false, "composer install", $stdout . $stderr);
        continue;
    }
    check(is_file("$plugin/vendor/composer/installed.json"), "composer install");

    [$code, $stdout, $stderr] = run([PHP_BINARY, "-d", "phar.readonly=0", BUILDER, $plugin, "--out", ".releases"]);
    check($code === 0, "builder exit code", $stdout . $stderr);
    echo preg_replace('/^/m', "       | ", rtrim($stdout)) . "\n";

    $pharPath = "$plugin/.releases/Fixture_Plugin_v2.0.0.phar";
    check(is_file($pharPath), "phar written to .releases/<name>_v<version>.phar");
    if(!is_file($pharPath)){
        continue;
    }

    $phar = new Phar($pharPath);
    $entries = [];
    $contents = [];
    $base = "phar://" . realpath($pharPath) . "/";
    foreach(new RecursiveIteratorIterator($phar) as $file){
        $relative = substr(str_replace("\\", "/", $file->getPathname()), strlen($base));
        $entries[] = $relative;
        $contents[$relative] = $file->getContent();
    }
    $sorted = $entries;
    sort($sorted, SORT_STRING);
    same($sorted, $entries, "deterministic (sorted) file order");

    $libRoot = $withPrefix ? "src/libs" : "src/acme/fixtureplugin/libs";
    $mainFile = $withPrefix ? "src/Main.php" : "src/acme/fixtureplugin/Main.php";
    $ns = "acme\\fixtureplugin\\libs\\";
    foreach(["$libRoot/acme/fixturelib/Greeter.php", "$libRoot/acme/fixturelib/sub/Thing.php", "$libRoot/acme/fixturelib/functions.php", "$libRoot/acme/fixturedep/Decorator.php", $mainFile, "plugin.yml", "resources/config.yml", "LICENSE", "licenses/acme/fixture-lib/LICENSE", "$libRoot/acme/resources/pack/data.txt"] as $expected){
        check(in_array($expected, $entries, true), "phar contains $expected");
    }
    check(array_filter($entries, static fn($e) => str_contains($e, "pocketmine") || str_contains($e, "serverdep") || str_contains($e, "server-dep")) === [], "server and server dependencies are not bundled");
    check(array_filter($entries, static fn($e) => str_starts_with($e, "tests/") || str_starts_with($e, "vendor/") || str_starts_with($e, "composer")) === [], "tests, vendor and composer files are not shipped");

    $greeter = $contents["$libRoot/acme/fixturelib/Greeter.php"] ?? "";
    check(str_contains($greeter, "namespace {$ns}acme\\fixturelib;"), "namespace declaration shaded");
    check(str_contains($greeter, "use {$ns}acme\\fixturedep\\Decorator;"), "use of a library dependency shaded");
    check(str_contains($greeter, "use {$ns}acme\\fixturelib\\sub\\Thing;"), "use of own namespace shaded");
    check(str_contains($greeter, "new \\{$ns}acme\\fixturelib\\sub\\Thing()"), "fully qualified name shaded");
    check(str_contains($greeter, "'{$ns}acme\\fixturelib\\Greeter'"), "single quoted class string shaded");
    check(str_contains($greeter, '"' . str_replace("\\", "\\\\", "{$ns}acme\\fixturelib\\Greeter") . '"'), "double quoted class string shaded");
    check(str_contains($greeter, "use pocketmine\\plugin\\PluginBase;"), "server reference untouched");
    $mainCode = $contents[$mainFile] ?? "";
    check(str_contains($mainCode, "use {$ns}acme\\fixturelib\\Greeter;"), "plugin's own use statement shaded");
    check(str_contains($mainCode, "use {$ns}acme\\fixturelib\\{sub\\Thing};"), "plugin's group use shaded");
    check(str_contains($mainCode, "use function {$ns}acme\\fixturelib\\greet_fn;"), "plugin's use function shaded");
    check(str_contains($mainCode, "\\pocketmine\\plugin\\PluginBase::class"), "plugin's server reference untouched");
    check(str_contains($mainCode, "require_once __DIR__ . '/libs/acme/fixturelib/functions.php';"), "autoload.files bootstrap injected into the main class file");
    $leftover = 0;
    foreach($contents as $path => $code){
        if(str_ends_with($path, ".php")){
            $leftover += preg_match_all('/(?<!libs\\\\)(?<![\w\\\\])acme\\\\fixture(lib|dep)/', str_replace("\\\\", "\\", $code));
        }
    }
    same(0, $leftover, "no unshaded reference to a bundled namespace remains");

    $lint = [];
    $lintDir = "$work/lint-" . ($withPrefix ? "a" : "b");
    foreach($contents as $path => $code){
        if(str_ends_with($path, ".php")){
            write("$lintDir/$path", $code);
            $lint[$path] = "$lintDir/$path";
        }
    }
    same([], lintFiles($lint), "every PHP file in the phar lints");
    unset($phar);

    // run the shaded code through a plain PSR-4 autoloader the way PocketMine's ClassLoader maps src-namespace-prefix
    $runner = "$work/runner-" . ($withPrefix ? "a" : "b") . ".php";
    write($runner, '<?php
$phar = $argv[1]; $prefix = $argv[2];
spl_autoload_register(static function(string $class) use ($phar, $prefix) : void{
    if($prefix !== "" && !str_starts_with($class, $prefix . "\\\\")){
        return;
    }
    $relative = $prefix === "" ? $class : substr($class, strlen($prefix) + 1);
    $file = "phar://" . $phar . "/src/" . str_replace("\\\\", "/", $relative) . ".php";
    if(is_file($file)){
        require $file;
    }
});
echo (new \\acme\\fixtureplugin\\Main())->run();
');
    [$code, $stdout, $stderr] = run([PHP_BINARY, $runner, realpath($pharPath), $withPrefix ? "acme\\fixtureplugin" : ""]);
    check($code === 0, "shaded library runs from the phar", $stdout . $stderr);
    check(str_contains($stdout, "[Hello x]|thing|{$ns}acme\\fixturelib\\Greeter|pocketmine\\plugin\\PluginBase|fn:{$ns}acme\\fixturelib\\greet_fn|literal-ok|literal2-ok"), "library output is correct (class strings resolve to shaded classes)", $stdout);
    check(str_ends_with($stdout, "#fn:{$ns}acme\\fixturelib\\greet_fn#thing#{$ns}acme\\fixturelib\\Greeter#pocketmine\\plugin\\PluginBase") || str_contains($stdout, "#thing#{$ns}acme\\fixturelib\\Greeter#pocketmine"), "plugin output is correct", $stdout);
    check(str_ends_with($stdout, "#res:ok"), "library resources are found relative to the shaded library code", $stdout);

    // --no-prune/--no-compress are accepted and the build is repeatable over an existing phar
    [$code, $stdout, $stderr] = run([PHP_BINARY, "-d", "phar.readonly=0", BUILDER, $plugin, "--no-prune", "--no-compress", "--out", "out2"]);
    check($code === 0 && is_file("$plugin/out2/Fixture_Plugin_v2.0.0.phar"), "--out / --no-prune / --no-compress", $stdout . $stderr);
    check(!is_dir("$plugin/out2/.staging-" . getmypid()) && glob("$plugin/out2/.staging-*") === [], "staging directory removed");
}

// a failing build: syntax error in the plugin source must fail the build
section("Lint failure");
$plugin = "$work/plugin-prefix";
write("$plugin/src/Broken.php", "<?php\nnamespace acme\\fixtureplugin;\nclass Broken{ public function x( }\n");
[$code, $stdout, $stderr] = run([PHP_BINARY, "-d", "phar.readonly=0", BUILDER, $plugin, "--out", "out3"]);
check($code === 1 && str_contains($stderr, "Broken.php"), "syntax error fails the build", $stdout . $stderr);
check(!is_file("$plugin/out3/Fixture_Plugin_v2.0.0.phar"), "no phar written on lint failure");

finish();
