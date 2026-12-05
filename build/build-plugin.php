#!/usr/bin/env php
<?php

/**
 * Release builder for PocketMine-MP plugins that use Composer libraries.
 *
 * During development a plugin uses its libraries through Composer (vendor/). At release this script copies the
 * libraries into the plugin .phar with their namespaces shaded (prefixed with "<plugin namespace>\libs\"), so that
 * two plugins bundling different versions of one library never conflict. It is the Composer-driven successor of the
 * Poggit virion "infection" builder.
 *
 * Usage:
 *   php -d phar.readonly=0 build/build-plugin.php [projectDir] [--out .releases] [--prefix <ns>] [--no-prune]
 *
 * See README.md of the plugin template for the design and the limitations.
 *
 * Requires PHP 8.3+ with ext-phar and ext-tokenizer. Reading plugin.yml needs ext-yaml or symfony/yaml (see parseYaml()).
 */

declare(strict_types=1);

namespace presentkim\pluginbuilder;

use Phar;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

final class BuildException extends RuntimeException{
}

function fail(string $message) : never{
    throw new BuildException($message);
}

function out(string $line = "") : void{
    echo $line . "\n";
}

function warn(string $message) : void{
    out("  [warn] " . $message);
}

/** Normalizes directory separators to "/" and removes trailing slashes */
function normalizePath(string $path) : string{
    return rtrim(str_replace("\\", "/", $path), "/");
}

/** @return list<string> relative file paths ("/" separated, sorted bytewise) of all regular files below $dir */
function listFiles(string $dir, bool $skipHidden = true, array $skipDirs = []) : array{
    $result = [];
    $walk = static function(string $current, string $relative) use (&$walk, &$result, $skipHidden, $skipDirs) : void{
        $entries = scandir($current);
        if($entries === false){
            return;
        }
        foreach($entries as $entry){
            if($entry === "." || $entry === ".." || ($skipHidden && $entry[0] === ".")){
                continue;
            }
            $full = $current . "/" . $entry;
            $rel = $relative === "" ? $entry : $relative . "/" . $entry;
            if(is_dir($full)){
                if(!in_array($entry, $skipDirs, true)){
                    $walk($full, $rel);
                }
            }elseif(is_file($full)){
                $result[] = $rel;
            }
        }
    };
    $walk(normalizePath($dir), "");
    sort($result, SORT_STRING);
    return $result;
}

/** @return list<string> names of the regular, non-hidden files directly inside $dir */
function topLevelFiles(string $dir) : array{
    $result = [];
    foreach(scandir($dir) ?: [] as $entry){
        if($entry[0] !== "." && is_file($dir . "/" . $entry)){
            $result[] = $entry;
        }
    }
    return $result;
}

function removeDir(string $dir) : void{
    if(!is_dir($dir)){
        return;
    }
    foreach(scandir($dir) as $entry){
        if($entry === "." || $entry === ".."){
            continue;
        }
        $full = $dir . "/" . $entry;
        if(is_dir($full) && !is_link($full)){
            removeDir($full);
        }else{
            unlink($full);
        }
    }
    rmdir($dir);
}

// ---------------------------------------------------------------------------------------------------------------------
// plugin.yml
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Parses YAML text the same way PocketMine-MP does: with ext-yaml when it is loaded (PocketMine-MP itself requires it),
 * else with symfony/yaml, looked up in the project's vendor directory and then in the builder's own.
 *
 * @return array<mixed>
 */
function parseYaml(string $text, string $projectDir) : array{
    if(function_exists("yaml_parse")){
        $data = @yaml_parse($text);
        if(!is_array($data)){
            fail("plugin.yml is not a valid YAML mapping");
        }
        return $data;
    }
    if(!class_exists(Yaml::class)){
        foreach([$projectDir . "/vendor/autoload.php", __DIR__ . "/../vendor/autoload.php"] as $autoload){
            if(is_file($autoload)){
                require_once $autoload;
                if(class_exists(Yaml::class)){
                    break;
                }
            }
        }
    }
    if(!class_exists(Yaml::class)){
        fail("Reading plugin.yml needs ext-yaml or symfony/yaml. Enable ext-yaml, or run 'composer require --dev symfony/yaml' in $projectDir");
    }
    try{
        $data = Yaml::parse($text);
    }catch(\Symfony\Component\Yaml\Exception\ParseException $e){
        fail("plugin.yml is not valid YAML: " . $e->getMessage());
    }
    if(!is_array($data)){
        fail("plugin.yml is not a valid YAML mapping");
    }
    return $data;
}

/**
 * Reads plugin.yml and checks the keys the builder needs.
 *
 * @return array<string, mixed>
 */
function readPluginYml(string $projectDir) : array{
    $path = $projectDir . "/plugin.yml";
    if(!is_file($path)){
        fail("plugin.yml not found in $projectDir");
    }
    $data = parseYaml((string) file_get_contents($path), $projectDir);

    foreach(["name", "main", "version"] as $key){
        if(!isset($data[$key]) || !is_scalar($data[$key]) || (string) $data[$key] === ""){
            fail("plugin.yml has no '$key'");
        }
        $data[$key] = (string) $data[$key];
    }
    if(isset($data["src-namespace-prefix"])){
        $data["src-namespace-prefix"] = trim((string) $data["src-namespace-prefix"], "\\");
    }
    return $data;
}

// ---------------------------------------------------------------------------------------------------------------------
// Composer metadata
// ---------------------------------------------------------------------------------------------------------------------

function isPlatformPackage(string $name) : bool{
    return $name === "php" || $name === "hhvm" || preg_match('/^(php-|ext-|lib-|composer-)/', $name) === 1;
}

/**
 * Reads vendor/composer/installed.json.
 *
 * @return array{packages: array<string, array<string, mixed>>, dev: array<string, true>}
 */
function loadInstalled(string $projectDir) : array{
    $installedPath = $projectDir . "/vendor/composer/installed.json";
    if(!is_file($installedPath)){
        fail("vendor/composer/installed.json not found. Run 'composer install' in $projectDir first.");
    }
    $json = json_decode((string) file_get_contents($installedPath), true);
    if(!is_array($json)){
        fail("vendor/composer/installed.json is not valid JSON");
    }
    // Composer 2 wraps the list in {"packages": [...], "dev-package-names": [...]}, Composer 1 used a bare list
    $list = $json["packages"] ?? $json;
    $dev = array_fill_keys($json["dev-package-names"] ?? [], true);

    $packages = [];
    foreach($list as $package){
        if(!is_array($package) || !isset($package["name"])){
            continue;
        }
        if(isset($package["install-path"])){
            $real = realpath($projectDir . "/vendor/composer/" . $package["install-path"]);
            $package["_path"] = $real === false ? null : normalizePath($real);
        }else{
            $package["_path"] = normalizePath($projectDir . "/vendor/" . $package["name"]);
        }
        $packages[$package["name"]] = $package;
    }
    return ["packages" => $packages, "dev" => $dev];
}

/**
 * Decides which installed packages are bundled into the phar.
 *
 * Bundled = non-dev packages, minus the server packages, minus everything the server depends on (transitively),
 * minus whatever the server replaces or provides, minus platform requirements.
 *
 * @param array<string, array<string, mixed>> $packages  installed packages keyed by name
 * @param array<string, true>                 $dev       names of dev-only packages
 * @param list<string>                        $serverNames
 * @return array{bundled: list<string>, skipped: array<string, string>, serverFound: list<string>}
 */
function resolveBundle(array $packages, array $dev, array $serverNames) : array{
    // name => package that provides it (itself, or through replace/provide)
    $providers = [];
    foreach($packages as $name => $package){
        $providers[$name] = $name;
    }
    foreach($packages as $name => $package){
        foreach(array_keys(($package["replace"] ?? []) + ($package["provide"] ?? [])) as $virtual){
            $providers[$virtual] ??= $name;
        }
    }

    $reason = [];
    $serverFound = [];
    $queue = [];
    foreach($serverNames as $serverName){
        if(isset($packages[$serverName])){
            $serverFound[] = $serverName;
            $reason[$serverName] = "server";
            $queue[] = $serverName;
        }
    }

    $provided = []; // names the server provides on its own
    while($queue !== []){
        $current = array_shift($queue);
        $package = $packages[$current];
        foreach(array_keys(($package["replace"] ?? []) + ($package["provide"] ?? [])) as $virtual){
            $provided[$virtual] = true;
        }
        foreach(array_keys($package["require"] ?? []) as $dependency){
            if(isPlatformPackage($dependency)){
                continue;
            }
            $target = $providers[$dependency] ?? null;
            if($target !== null && !isset($reason[$target])){
                $reason[$target] = "dependency of the server ($current)";
                $queue[] = $target;
            }
        }
    }
    foreach($provided as $virtual => $_){
        if(isset($packages[$virtual]) && !isset($reason[$virtual])){
            $reason[$virtual] = "provided or replaced by the server";
        }
    }

    $bundled = [];
    $skipped = [];
    foreach($packages as $name => $package){
        if(isset($reason[$name])){
            $skipped[$name] = $reason[$name];
        }elseif(isset($dev[$name])){
            $skipped[$name] = "dev-only";
        }elseif(isPlatformPackage($name)){
            $skipped[$name] = "platform";
        }else{
            $bundled[] = $name;
        }
    }
    ksort($skipped);
    return ["bundled" => orderByDependency($bundled, $packages), "skipped" => $skipped, "serverFound" => $serverFound];
}

/**
 * Dependencies first, ties alphabetical (same idea as Composer's autoload files order). A requirement on a name that a
 * listed package replaces or provides counts as a requirement on that package. Cycles are broken at the first package
 * visited again, so the result always lists every name exactly once.
 *
 * @param list<string> $names
 * @param array<string, array<string, mixed>> $packages
 * @return list<string>
 */
function orderByDependency(array $names, array $packages) : array{
    sort($names, SORT_STRING);
    // required name => listed package that satisfies it (itself, or through replace/provide)
    $providers = array_combine($names, $names);
    foreach($names as $name){
        foreach(array_keys(($packages[$name]["replace"] ?? []) + ($packages[$name]["provide"] ?? [])) as $virtual){
            $providers[$virtual] ??= $name;
        }
    }
    $ordered = [];
    $state = [];
    $visit = static function(string $name) use (&$visit, &$ordered, &$state, $providers, $packages) : void{
        if(isset($state[$name])){
            return;
        }
        $state[$name] = true;
        $dependencies = array_keys($packages[$name]["require"] ?? []);
        sort($dependencies, SORT_STRING);
        foreach($dependencies as $dependency){
            $target = $providers[$dependency] ?? null;
            if($target !== null && $target !== $name){
                $visit($target);
            }
        }
        $ordered[] = $name;
    };
    foreach($names as $name){
        $visit($name);
    }
    return $ordered;
}

/**
 * Normalizes the autoload section of an installed package into absolute source directories.
 *
 * @param array<string, mixed> $package
 * @return array{
 *     namespaces: array<string, list<string>>,
 *     files: list<string>,
 *     warnings: list<string>
 * } namespaces: namespace without trailing "\" => absolute directories whose files are namespace "root" files
 */
function collectAutoload(array $package) : array{
    $base = $package["_path"] ?? null;
    $name = $package["name"];
    $namespaces = [];
    $files = [];
    $warnings = [];
    if($base === null || !is_dir($base)){
        return ["namespaces" => [], "files" => [], "warnings" => ["$name: install path not found"]];
    }
    $autoload = $package["autoload"] ?? [];

    foreach($autoload["psr-4"] ?? [] as $namespace => $paths){
        $namespace = trim($namespace, "\\");
        if($namespace === ""){
            $warnings[] = "$name: PSR-4 mapping with an empty namespace cannot be shaded, ignored";
            continue;
        }
        foreach((array) $paths as $path){
            $dir = normalizePath($base . "/" . trim($path, "/"));
            if(is_dir($dir)){
                $namespaces[$namespace][] = $dir;
            }
        }
    }
    foreach($autoload["psr-0"] ?? [] as $namespace => $paths){
        $namespace = trim($namespace, "\\");
        if($namespace === "" || str_contains($namespace, "_") && !str_contains($namespace, "\\")){
            $warnings[] = "$name: PSR-0 mapping '$namespace' (global or underscore-style) cannot be shaded, ignored";
            continue;
        }
        foreach((array) $paths as $path){
            // PSR-0: "Foo\Bar" in "src/" lives at src/Foo/Bar/..., which equals a PSR-4 root for that directory
            $dir = normalizePath($base . "/" . trim($path, "/") . "/" . str_replace("\\", "/", $namespace));
            if(is_dir($dir)){
                $namespaces[$namespace][] = $dir;
            }
        }
    }
    foreach($autoload["files"] ?? [] as $file){
        $full = normalizePath($base . "/" . $file);
        if(is_file($full)){
            $files[] = $full;
        }else{
            $warnings[] = "$name: autoload file '$file' not found";
        }
    }
    foreach($autoload["classmap"] ?? [] as $path){
        $full = normalizePath($base . "/" . trim($path, "/"));
        $covered = false;
        foreach($namespaces as $dirs){
            foreach($dirs as $dir){
                if($full === $dir || str_starts_with($full . "/", $dir . "/")){
                    $covered = true;
                }
            }
        }
        if(!$covered){
            $warnings[] = "$name: classmap '$path' has no namespace mapping and cannot be shaded, ignored";
        }
    }
    foreach($namespaces as $namespace => $dirs){
        $namespaces[$namespace] = array_values(array_unique($dirs));
    }
    return ["namespaces" => $namespaces, "files" => $files, "warnings" => $warnings];
}

// ---------------------------------------------------------------------------------------------------------------------
// Namespace shading (the token based successor of Poggit's change_dna())
// ---------------------------------------------------------------------------------------------------------------------

final class Shader{
    /** @var array<string, string> lower-cased original namespace => shaded namespace */
    private array $map = [];
    private string $stringPattern = "";

    /** @param array<string, string> $namespaces original namespace => shaded namespace (no leading or trailing "\") */
    public function __construct(array $namespaces){
        foreach($namespaces as $original => $shaded){
            $this->map[strtolower($original)] = $shaded;
        }
        if($namespaces === []){
            return;
        }
        $originals = array_keys($namespaces);
        usort($originals, static fn(string $a, string $b) => strlen($b) <=> strlen($a));
        $alternatives = [];
        foreach($originals as $original){
            $alternatives[] = implode('(?:\\\\{1,2})', array_map(static fn(string $s) => preg_quote($s, "/"), explode("\\", $original)));
        }
        $this->stringPattern = '/(?<![\w\\\\\x80-\xff])(\\\\{1,2})?(' . implode("|", $alternatives) . ')(?=(\\\\{1,2})[A-Za-z_\x80-\xff]|\z)/i';
    }

    /**
     * Maps a (qualified) name, longest namespace first. Names equal to a bundled namespace are mapped, too.
     *
     * @return string|null the shaded name or null when it does not belong to a bundled namespace
     */
    public function mapName(string $name) : ?string{
        $parts = explode("\\", $name);
        for($i = count($parts); $i >= 1; --$i){
            $candidate = strtolower(implode("\\", array_slice($parts, 0, $i)));
            if(isset($this->map[$candidate])){
                return implode("\\", [$this->map[$candidate], ...array_slice($parts, $i)]);
            }
        }
        return null;
    }

    /** Rewrites bundled namespaces inside the contents of a string literal ('a\b', "a\\b", heredoc) */
    private function mapString(string $contents) : string{
        if($this->stringPattern === "" || !str_contains($contents, "\\")){
            return $contents; // a namespaced name always contains a backslash
        }
        return (string) preg_replace_callback($this->stringPattern, function(array $m) : string{
            $core = $m[2];
            $double = str_contains($core, "\\\\") || str_starts_with($m[1], "\\\\") || ($m[3] ?? "") === "\\\\";
            $separator = $double ? "\\\\" : "\\";
            $normalized = (string) preg_replace('/\\\\{1,2}/', "\\\\", $core);
            if(($m[3] ?? "") === "" && !str_contains($normalized, "\\")){
                return $m[0]; // a lone single-segment word such as 'Foo' is not treated as a namespace
            }
            $shaded = $this->mapName($normalized);
            if($shaded === null){
                return $m[0];
            }
            return $m[1] . str_replace("\\", $separator, $shaded);
        }, $contents);
    }

    /** Rewrites all references to bundled namespaces in the PHP source $code */
    public function rewrite(string $code) : string{
        if($this->map === []){
            return $code;
        }
        $tokens = token_get_all($code);

        // index of the previous / next significant (non whitespace/comment) token
        $significant = [];
        foreach($tokens as $index => $token){
            if(!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)){
                $significant[] = $index;
            }
        }
        $position = array_flip($significant);

        $result = "";
        foreach($tokens as $index => $token){
            if(!is_array($token)){
                $result .= $token;
                continue;
            }
            [$id, $text] = $token;
            switch($id){
                case T_NAME_QUALIFIED:
                    $text = $this->mapName($text) ?? $text;
                    break;
                case T_NAME_FULLY_QUALIFIED:
                    $mapped = $this->mapName(substr($text, 1));
                    $text = $mapped === null ? $text : "\\" . $mapped;
                    break;
                case T_STRING:
                    // "namespace Foo;" and the "Foo" of "use Foo\{A, B};" are plain T_STRING tokens
                    if(isset($position[$index])){
                        $p = $position[$index];
                        $previous = $p > 0 ? $tokens[$significant[$p - 1]] : null;
                        $next = $significant[$p + 1] ?? null;
                        $afterNamespace = is_array($previous) && $previous[0] === T_NAMESPACE;
                        $groupUse = $next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_NS_SEPARATOR;
                        if($afterNamespace || $groupUse){
                            $text = $this->mapName($text) ?? $text;
                        }
                    }
                    break;
                case T_CONSTANT_ENCAPSED_STRING:
                case T_ENCAPSED_AND_WHITESPACE:
                    $text = $this->mapString($text);
                    break;
            }
            $result .= $text;
        }
        return $result;
    }
}

/**
 * Inserts "require_once" lines right after the namespace declaration of $code.
 *
 * @param list<string> $paths paths relative to the directory of the file, e.g. "libs/foo/functions.php"
 */
function injectRequires(string $code, array $paths) : string{
    $tokens = token_get_all($code);
    $count = count($tokens);
    $insertAfter = null;
    for($i = 0; $i < $count; ++$i){
        if(is_array($tokens[$i]) && $tokens[$i][0] === T_NAMESPACE){
            for($j = $i + 1; $j < $count; ++$j){
                $token = $tokens[$j];
                if(is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)){
                    continue;
                }
                if(is_array($token) && ($token[0] === T_STRING || $token[0] === T_NAME_QUALIFIED)){
                    for($k = $j + 1; $k < $count; ++$k){
                        if($tokens[$k] === ";" || $tokens[$k] === "{"){
                            $insertAfter = $k;
                            break 3;
                        }
                    }
                }
                break; // "namespace\foo" operator or garbage: not a declaration
            }
        }
    }
    if($insertAfter === null){
        fail("cannot inject autoload files: the main class file has no namespace declaration");
    }
    $lines = "";
    foreach($paths as $path){
        $lines .= "\n\nrequire_once __DIR__ . " . var_export("/" . $path, true) . ";";
    }
    // keep the original line count intact for the rest of the file
    $result = "";
    foreach($tokens as $i => $token){
        $result .= is_array($token) ? $token[1] : $token;
        if($i === $insertAfter){
            $result .= " /* shaded library bootstrap */" . $lines;
        }
    }
    return $result;
}

// ---------------------------------------------------------------------------------------------------------------------
// Lint
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Runs "php -l" with the running PHP binary for each file (8 in parallel).
 *
 * @param array<string, string> $files label => absolute path
 * @return array<string, string> label => error output of every file that failed
 */
function lintFiles(array $files) : array{
    $errors = [];
    $running = [];
    $queue = $files;
    while($queue !== [] || $running !== []){
        while($queue !== [] && count($running) < 8){
            $label = array_key_first($queue);
            $path = array_shift($queue);
            $process = proc_open([PHP_BINARY, "-n", "-l", $path], [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes);
            if(!is_resource($process)){
                fail("cannot start " . PHP_BINARY . " for linting");
            }
            $running[$label] = [$process, $pipes];
        }
        foreach($running as $label => [$process, $pipes]){
            $status = proc_get_status($process);
            if($status["running"]){
                continue;
            }
            $output = trim((string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);
            // proc_close returns -1 when proc_get_status already reaped the process, so prefer the status code
            $exit = $status["exitcode"] >= 0 ? $status["exitcode"] : $code;
            if($exit !== 0){
                $errors[$label] = $output;
            }
            unset($running[$label]);
        }
        if($running !== []){
            usleep(1000);
        }
    }
    return $errors;
}

// ---------------------------------------------------------------------------------------------------------------------
// Build
// ---------------------------------------------------------------------------------------------------------------------

/**
 * @param array<string, mixed> $options  keys: out, prefix, prune, servers, compress
 * @return string path of the written phar
 */
function build(string $projectDir, array $options) : string{
    $start = microtime(true);
    if(ini_get("phar.readonly") !== "0" && ini_get("phar.readonly") !== ""){
        fail("phar.readonly is enabled. Run with: php -d phar.readonly=0 " . ($_SERVER["argv"][0] ?? "build-plugin.php"));
    }

    $pluginYml = readPluginYml($projectDir);
    $name = $pluginYml["name"];
    $version = $pluginYml["version"];
    $main = trim($pluginYml["main"], "\\");
    $srcPrefix = (string) ($pluginYml["src-namespace-prefix"] ?? "");
    out("Building $name v$version");

    $pos = strrpos($main, "\\");
    $mainNamespace = $pos === false ? "" : substr($main, 0, $pos);
    $root = $srcPrefix !== "" ? $srcPrefix : $mainNamespace;
    $shadePrefix = trim((string) ($options["prefix"] ?? ""), "\\");
    if($shadePrefix === ""){
        $shadePrefix = ($root === "" ? "" : $root . "\\") . "libs";
    }
    if($srcPrefix !== "" && !str_starts_with(strtolower($shadePrefix) . "\\", strtolower($srcPrefix) . "\\")){
        fail("the shade prefix '$shadePrefix' must be inside src-namespace-prefix '$srcPrefix', otherwise PocketMine cannot autoload it");
    }
    $namespaceToPath = static function(string $namespace) use ($srcPrefix) : string{
        if($srcPrefix !== ""){
            $namespace = ltrim(substr($namespace, strlen($srcPrefix)), "\\");
        }
        return "src/" . ($namespace === "" ? "" : str_replace("\\", "/", $namespace) . "/");
    };

    // --- which packages are bundled ---
    $installed = loadInstalled($projectDir);
    $resolved = resolveBundle($installed["packages"], $installed["dev"], $options["servers"]);
    if($resolved["serverFound"] === []){
        warn("no server package (" . implode(", ", $options["servers"]) . ") is installed: server dependencies cannot be excluded, "
            . "all non-dev packages will be bundled");
    }
    out("Server: " . ($resolved["serverFound"] === [] ? "(none)" : implode(", ", $resolved["serverFound"])));
    out("Shade prefix: $shadePrefix\\");
    out("Bundled packages (" . count($resolved["bundled"]) . "):");
    foreach($resolved["bundled"] as $bundledName){
        out("  + $bundledName " . ($installed["packages"][$bundledName]["version"] ?? ""));
    }
    $skippedNotes = [];
    foreach($resolved["skipped"] as $skippedName => $why){
        $skippedNotes[$why][] = $skippedName;
    }
    out("Skipped packages (" . count($resolved["skipped"]) . "):");
    foreach($skippedNotes as $why => $names){
        out("  - $why: " . implode(", ", $names));
    }

    // --- collect library sources ---
    /** @var array<string, string> $files phar path => contents (php files are shaded later) */
    $files = [];
    /** @var array<string, string> $phpFiles phar path => original PHP source */
    $phpFiles = [];
    $namespaceMap = [];
    /** @var list<array{string, string}> $libraryFiles [package, absolute path] of all autoload.files */
    $bootstrapSources = [];
    $sourceToPhar = [];
    $addFile = static function(string $pharPath, string $contents, string $origin) use (&$files, &$phpFiles) : void{
        if(isset($files[$pharPath]) || isset($phpFiles[$pharPath])){
            $existing = $phpFiles[$pharPath] ?? $files[$pharPath];
            if($existing !== $contents){
                fail("two different files would be written to $pharPath (second one from $origin)");
            }
        }
        if(str_ends_with($pharPath, ".php")){
            $phpFiles[$pharPath] = $contents;
        }else{
            $files[$pharPath] = $contents;
        }
    };

    $shadedPaths = [];
    foreach($resolved["bundled"] as $packageName){
        $package = $installed["packages"][$packageName];
        $autoload = collectAutoload($package);
        foreach($autoload["warnings"] as $warning){
            warn($warning);
        }
        if($autoload["namespaces"] === [] && $autoload["files"] === []){
            warn("$packageName has nothing to bundle (no PSR-4/PSR-0/files autoload)");
            continue;
        }
        foreach($autoload["namespaces"] as $namespace => $dirs){
            $shaded = $shadePrefix . "\\" . $namespace;
            $namespaceMap[$namespace] = $shaded;
            foreach($dirs as $dir){
                // under PSR-4 the package root directory is only copied for php files and without tests/vendor
                $isRoot = $dir === $package["_path"];
                foreach(listFiles($dir, true, $isRoot ? ["tests", "Tests", "vendor", "node_modules"] : []) as $rel){
                    if($isRoot && !str_ends_with($rel, ".php")){
                        continue;
                    }
                    $pharPath = $namespaceToPath($shaded) . $rel;
                    $addFile($pharPath, (string) file_get_contents($dir . "/" . $rel), $packageName);
                    $sourceToPhar[$dir . "/" . $rel] = $pharPath;
                    $shadedPaths[$pharPath] = $packageName;
                }
            }
        }
        // resources/ of the package: copied next to its shaded sources so that the package root seen from its code
        // (dirname(__DIR__, n) . "/resources/...") points at them, the same layout as in vendor/
        $resourceDir = $package["_path"] . "/resources";
        if(is_dir($resourceDir)){
            $roots = [];
            foreach($autoload["namespaces"] as $namespace => $dirs){
                foreach($dirs as $dir){
                    $relativeDir = trim(substr($dir, strlen($package["_path"])), "/");
                    $depth = $relativeDir === "" ? 0 : substr_count($relativeDir, "/") + 1;
                    $segments = explode("/", rtrim($namespaceToPath($namespaceMap[$namespace]), "/"));
                    if($depth >= count($segments)){
                        warn("$packageName: resources/ not bundled, its autoload directory '$relativeDir' is deeper than the shaded path");
                        continue;
                    }
                    $roots[implode("/", array_slice($segments, 0, count($segments) - $depth))] = true;
                }
            }
            foreach(array_keys($roots) as $root){
                $count = 0;
                foreach(listFiles($resourceDir) as $rel){
                    $addFile("$root/resources/$rel", (string) file_get_contents("$resourceDir/$rel"), $packageName);
                    ++$count;
                }
                out("  resources of $packageName: $count files at $root/resources/");
            }
        }
        foreach($autoload["files"] as $file){
            if(!isset($sourceToPhar[$file])){
                $pharPath = $namespaceToPath($shadePrefix) . "_autoload/" . $packageName . "/"
                    . ltrim(substr($file, strlen($package["_path"])), "/");
                $addFile($pharPath, (string) file_get_contents($file), $packageName);
                $sourceToPhar[$file] = $pharPath;
            }
            $bootstrapSources[] = [$packageName, $sourceToPhar[$file]];
        }
        foreach(topLevelFiles($package["_path"]) as $rel){
            if(preg_match('/^(LICENSE|LICENCE|COPYING|NOTICE)/i', $rel) === 1){
                $addFile("licenses/$packageName/$rel", (string) file_get_contents($package["_path"] . "/" . $rel), $packageName);
            }
        }
    }
    if($namespaceMap !== []){
        out("Shaded namespaces:");
        ksort($namespaceMap);
        foreach($namespaceMap as $original => $shaded){
            out("  $original -> $shaded");
        }
    }

    // --- plugin's own files ---
    if(!is_dir($projectDir . "/src")){
        fail("src/ directory not found in $projectDir");
    }
    $ownFiles = 0;
    foreach(listFiles($projectDir . "/src") as $rel){
        $addFile("src/$rel", (string) file_get_contents($projectDir . "/src/$rel"), "plugin");
        ++$ownFiles;
    }
    $mainRelative = ($srcPrefix !== "" ? ltrim(substr($main, strlen($srcPrefix)), "\\") : $main);
    if($srcPrefix !== "" && !str_starts_with(strtolower($main) . "\\", strtolower($srcPrefix) . "\\")){
        fail("main '$main' is not inside src-namespace-prefix '$srcPrefix'");
    }
    $mainPath = "src/" . str_replace("\\", "/", $mainRelative) . ".php";
    if(!isset($phpFiles[$mainPath])){
        fail("main class file $mainPath not found. With src-namespace-prefix '" . $srcPrefix . "' the class '$main' must be at $mainPath");
    }
    $addFile("plugin.yml", (string) file_get_contents($projectDir . "/plugin.yml"), "plugin");
    if(is_dir($projectDir . "/resources")){
        foreach(listFiles($projectDir . "/resources") as $rel){
            $addFile("resources/$rel", (string) file_get_contents($projectDir . "/resources/$rel"), "plugin");
        }
    }
    foreach(topLevelFiles($projectDir) as $rel){
        if(preg_match('/^(LICENSE|LICENCE|COPYING)/i', $rel) === 1){
            $addFile($rel, (string) file_get_contents($projectDir . "/" . $rel), "plugin");
        }
    }

    // --- shade ---
    $shader = new Shader($namespaceMap);
    $rewritten = 0;
    foreach($phpFiles as $pharPath => $code){
        $new = $shader->rewrite($code);
        if($new !== $code){
            ++$rewritten;
        }
        $phpFiles[$pharPath] = $new;
    }

    // --- autoload.files bootstrap ---
    if($bootstrapSources !== []){
        $relatives = [];
        $mainDir = dirname($mainPath);
        foreach($bootstrapSources as [$packageName, $pharPath]){
            $relatives[] = relativePath($mainDir, $pharPath);
            out("  autoload file of $packageName: loaded from the main class ($pharPath)");
        }
        $phpFiles[$mainPath] = injectRequires($phpFiles[$mainPath], $relatives);
    }

    // --- write staging dir and lint ---
    $outDir = normalizePath($options["out"]);
    if($outDir[0] !== "/" && !preg_match('/^[A-Za-z]:/', $outDir)){
        $outDir = $projectDir . "/" . $outDir;
    }
    if(!is_dir($outDir) && !mkdir($outDir, 0777, true)){
        fail("cannot create output directory $outDir");
    }
    $outDir = normalizePath(realpath($outDir));
    $staging = $outDir . "/.staging-" . getmypid();
    removeDir($staging);
    $all = $files + $phpFiles;
    ksort($all, SORT_STRING);
    $phpToLint = [];
    try{
        foreach($all as $pharPath => $contents){
            $target = $staging . "/" . $pharPath;
            if(!is_dir(dirname($target))){
                mkdir(dirname($target), 0777, true);
            }
            file_put_contents($target, isset($phpFiles[$pharPath]) ? $phpFiles[$pharPath] : $contents);
            if(isset($phpFiles[$pharPath])){
                $phpToLint[$pharPath] = $target;
            }
        }
        out("Linting " . count($phpToLint) . " PHP files with " . PHP_BINARY . " ...");
        $errors = lintFiles($phpToLint);
        if($errors !== []){
            $message = "syntax errors in generated files:";
            foreach($errors as $pharPath => $error){
                $message .= "\n  $pharPath: $error";
            }
            fail($message);
        }

        // --- phar ---
        $safeName = (string) preg_replace('/[^A-Za-z0-9_.\-]+/', "_", $name);
        $safeVersion = (string) preg_replace('/[^A-Za-z0-9_.\-+]+/', "_", $version);
        $pharPath = $outDir . "/{$safeName}_v{$safeVersion}.phar";
        writePhar($pharPath, $pluginYml, $staging, array_keys($all));
    }finally{
        removeDir($staging);
    }

    // --- prune ---
    $pruned = false;
    if(($options["prune"] ?? true) && isset($installed["packages"]["presentkim/play-sound-utils"]) && in_array("presentkim/play-sound-utils", $resolved["bundled"], true)){
        $tool = $installed["packages"]["presentkim/play-sound-utils"]["_path"] . "/tools/prune-vanilla-play-sounds-phar.php";
        if(!is_file($tool)){
            warn("presentkim/play-sound-utils is bundled but its prune tool was not found at $tool");
        }else{
            out("Pruning vanilla play sounds ...");
            $process = proc_open([PHP_BINARY, "-d", "phar.readonly=0", $tool, $pharPath], [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            $code = proc_close($process);
            foreach(preg_split('/\R/', trim((string) $stdout . "\n" . (string) $stderr)) as $line){
                if($line !== ""){
                    out("  | $line");
                }
            }
            if($code !== 0){
                fail("prune tool failed with exit code $code");
            }
            $pruned = true;
        }
    }

    // PHP caches opened phars per path, and the pruner replaced the file behind that cache: finish in a fresh process
    $compressed = ($options["compress"] ?? true) && Phar::canCompress(Phar::GZ);
    $command = [PHP_BINARY, "-d", "phar.readonly=0", __FILE__, "--finalize", $pharPath];
    if($pruned){
        $command[] = "--lint"; // the pruner rewrote PHP files inside the phar
    }
    if($compressed){
        $command[] = "--compress";
    }
    $process = proc_open($command, [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    if(proc_close($process) !== 0){
        fail("finalizing the phar failed:\n" . trim($stdout . $stderr));
    }

    out("");
    out("Plugin files : $ownFiles (src), " . count($shadedPaths) . " bundled library files, $rewritten files with rewritten references");
    out("Phar         : $pharPath (" . number_format((int) filesize($pharPath)) . " bytes, " . ($compressed ? "GZ" : "uncompressed") . ($pruned ? ", pruned" : "") . ")");
    out("Done in " . round(microtime(true) - $start, 2) . "s");
    return $pharPath;
}

/** Relative path from directory $fromDir to file $toFile (both phar-internal, "/" separated) */
function relativePath(string $fromDir, string $toFile) : string{
    $from = $fromDir === "." || $fromDir === "" ? [] : explode("/", $fromDir);
    $to = explode("/", $toFile);
    while($from !== [] && count($to) > 1 && $from[0] === $to[0]){
        array_shift($from);
        array_shift($to);
    }
    return implode("/", [...array_fill(0, count($from), ".."), ...$to]);
}

/**
 * @param array<string, mixed> $pluginYml
 * @param list<string> $paths phar paths in the order they are added (already sorted)
 */
function writePhar(string $pharPath, array $pluginYml, string $stagingDir, array $paths) : void{
    $epoch = getenv("SOURCE_DATE_EPOCH");
    $time = $epoch !== false && ctype_digit($epoch) ? (int) $epoch : time();
    $authors = $pluginYml["authors"] ?? $pluginYml["author"] ?? "";
    $metadata = [
        "name" => $pluginYml["name"],
        "version" => $pluginYml["version"],
        "main" => $pluginYml["main"],
        "api" => $pluginYml["api"] ?? "",
        "depend" => $pluginYml["depend"] ?? "",
        "description" => $pluginYml["description"] ?? "",
        "authors" => $authors,
        "website" => $pluginYml["website"] ?? "",
        "creationDate" => $time,
    ];
    $lines = [];
    foreach($metadata as $key => $value){
        $lines[] = ucfirst($key) . ": " . (is_array($value) ? implode(", ", $value) : (string) $value);
    }
    $banner = "PocketMine-MP plugin {$metadata["name"]} v{$metadata["version"]}\n"
        . "This file has been generated by presentkim-pm/plugin-template build-plugin.php at " . date("r", $time) . "\n"
        . "----------------\n" . implode("\n", $lines) . "\n";
    $stub = "<?php echo " . var_export($banner, true) . "; __HALT_COMPILER();";

    if(file_exists($pharPath)){
        try{
            Phar::unlinkArchive($pharPath);
        }catch(\Throwable){
            unlink($pharPath);
        }
    }
    $phar = new Phar($pharPath);
    $phar->setMetadata($metadata);
    $phar->setStub($stub);
    $phar->setSignatureAlgorithm(Phar::SHA256);
    $phar->startBuffering();
    foreach($paths as $path){
        $phar->addFile($stagingDir . "/" . $path, $path);
    }
    $phar->stopBuffering();
    unset($phar);
}

// ---------------------------------------------------------------------------------------------------------------------
// CLI
// ---------------------------------------------------------------------------------------------------------------------

function usage() : string{
    return <<<TXT
Usage: php -d phar.readonly=0 build-plugin.php [projectDir] [options]

  projectDir        directory with plugin.yml, src/ and an installed vendor/ (default: current directory)
  --out <dir>       output directory, relative to projectDir (default: .releases)
  --prefix <ns>     full namespace prefix for bundled libraries
                    (default: <src-namespace-prefix or namespace of main>\\libs)
  --server <name>   package name of the server (repeatable, default: axolotl-pm/pocketmine-mp, pocketmine/pocketmine-mp)
  --no-prune        do not run the play-sound-utils prune tool
  --no-compress     do not compress the phar entries with GZ
  -h, --help        show this help

TXT;
}

/** Internal second stage, run in a fresh process: optional lint of all PHP files in the phar, optional GZ compression */
function finalizePhar(string $pharPath, bool $lint, bool $compress) : void{
    if($lint){
        $dir = dirname($pharPath) . "/.verify-" . getmypid();
        try{
            $phar = new Phar($pharPath);
            $base = "phar://" . str_replace("\\", "/", realpath($pharPath)) . "/";
            $toLint = [];
            foreach(new \RecursiveIteratorIterator($phar) as $entry){
                $relative = substr(str_replace("\\", "/", $entry->getPathname()), strlen($base));
                if(str_ends_with($relative, ".php")){
                    $target = $dir . "/" . $relative;
                    if(!is_dir(dirname($target))){
                        mkdir(dirname($target), 0777, true);
                    }
                    file_put_contents($target, $entry->getContent());
                    $toLint[$relative] = $target;
                }
            }
            unset($entry, $phar);
            $errors = lintFiles($toLint);
            if($errors !== []){
                fail("syntax errors after pruning:\n" . implode("\n", array_map(static fn($k, $v) => "  $k: $v", array_keys($errors), $errors)));
            }
        }finally{
            removeDir($dir);
        }
    }
    if($compress){
        $phar = new Phar($pharPath);
        $phar->compressFiles(Phar::GZ);
    }
}

function main(array $argv) : int{
    if(($argv[1] ?? "") === "--finalize"){
        try{
            finalizePhar($argv[2], in_array("--lint", $argv, true), in_array("--compress", $argv, true));
        }catch(BuildException $e){
            fwrite(STDERR, $e->getMessage() . "\n");
            return 1;
        }
        return 0;
    }
    $options = ["out" => ".releases", "prefix" => "", "prune" => true, "compress" => true, "servers" => []];
    $projectDir = null;
    for($i = 1; $i < count($argv); ++$i){
        $arg = $argv[$i];
        switch(true){
            case $arg === "-h" || $arg === "--help":
                echo usage();
                return 0;
            case $arg === "--no-prune":
                $options["prune"] = false;
                break;
            case $arg === "--no-compress":
                $options["compress"] = false;
                break;
            case in_array($arg, ["--out", "--prefix", "--server"], true) || preg_match('/^--(out|prefix|server)=/', $arg) === 1:
                if(str_contains($arg, "=")){
                    [$flag, $value] = explode("=", $arg, 2);
                }else{
                    $flag = $arg;
                    $value = $argv[++$i] ?? null;
                    if($value === null){
                        fwrite(STDERR, "error: $flag needs a value\n");
                        return 2;
                    }
                }
                if($flag === "--server"){
                    $options["servers"][] = $value;
                }else{
                    $options[substr($flag, 2)] = $value;
                }
                break;
            case str_starts_with($arg, "-"):
                fwrite(STDERR, "error: unknown option $arg\n\n" . usage());
                return 2;
            default:
                $projectDir = $arg;
        }
    }
    if($options["servers"] === []){
        $options["servers"] = ["axolotl-pm/pocketmine-mp", "pocketmine/pocketmine-mp"];
    }
    $real = realpath($projectDir ?? getcwd());
    if($real === false || !is_dir($real)){
        fwrite(STDERR, "error: project directory not found\n");
        return 2;
    }
    try{
        build(normalizePath($real), $options);
    }catch(BuildException $e){
        fwrite(STDERR, "\nBUILD FAILED: " . $e->getMessage() . "\n");
        return 1;
    }
    return 0;
}

if(PHP_SAPI === "cli" && !defined("PLUGIN_BUILDER_AS_LIBRARY")){
    exit(main($_SERVER["argv"]));
}
