<?php

/**
 * Post-traitement de la spécification OpenAPI générée par Scribe
 * (public/docs/openapi.yaml).
 *
 * Le visualiseur API de data.gouv.fr (fiche dataservice) affiche chaque
 * `example` par interpolation JS (`Ex : ${example}`) : un exemple de type
 * tableau/objet apparaît alors comme « [object Object],[object Object],… ».
 * Ce script remplace tout `example` non scalaire par sa version JSON
 * sérialisée en chaîne (lisible et copiable telle quelle).
 *
 * Usage (après chaque `php artisan scribe:generate`) :
 *   php scripts/fix-openapi-examples.php [chemin/vers/openapi.yaml]
 *
 * Script autonome : autoload Composer uniquement, pas de bootstrap Laravel.
 */

use Symfony\Component\Yaml\Yaml;

require __DIR__.'/../vendor/autoload.php';

$path = $argv[1] ?? __DIR__.'/../public/docs/openapi.yaml';

if (! is_file($path)) {
    fwrite(STDERR, "Fichier introuvable : {$path}\n");
    exit(1);
}

$spec = Yaml::parseFile($path);

$changed = 0;

$fix = function (&$node) use (&$fix, &$changed): void {
    if (! is_array($node)) {
        return;
    }
    foreach ($node as $key => &$value) {
        if ($key === 'example' && is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $changed++;

            continue;
        }
        $fix($value);
    }
    unset($value);
};

$fix($spec);

file_put_contents(
    $path,
    Yaml::dump($spec, 20, 2, Yaml::DUMP_OBJECT | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE)
);

echo "{$changed} exemple(s) non scalaire(s) sérialisé(s) en JSON dans {$path}\n";
