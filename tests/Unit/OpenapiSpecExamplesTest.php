<?php

namespace Tests\Unit;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class OpenapiSpecExamplesTest extends TestCase
{
    public function test_les_exemples_non_scalaires_du_spec_sont_des_chaines_json(): void
    {
        // Le visualiseur API de data.gouv.fr affiche chaque `example` par
        // interpolation JS : un exemple tableau/objet y apparaît comme
        // « [object Object],… ». scripts/fix-openapi-examples.php les
        // sérialise en chaîne JSON après chaque scribe:generate.
        $path = public_path('docs/openapi.yaml');
        $this->assertFileExists($path);

        $spec = Yaml::parseFile($path);

        $nonScalaires = [];
        $collect = function (&$node, string $where) use (&$collect, &$nonScalaires): void {
            if (! is_array($node)) {
                return;
            }
            foreach ($node as $key => &$value) {
                if ($key === 'example' && is_array($value)) {
                    $nonScalaires[] = $where;

                    continue;
                }
                $collect($value, $where.'/'.$key);
            }
            unset($value);
        };
        $collect($spec, '');

        $this->assertSame([], $nonScalaires, 'Exemples non scalaires dans openapi.yaml : '.implode(', ', array_slice($nonScalaires, 0, 5)));
    }
}
