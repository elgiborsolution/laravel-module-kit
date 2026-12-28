<?php

namespace ElgiborSolution\ModuleKit\Tests\Unit;

use ElgiborSolution\ModuleKit\Generator\Php;
use ElgiborSolution\ModuleKit\Spec\SpecLoader;
use ElgiborSolution\ModuleKit\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

class PhpLiteralTest extends TestCase
{
    public function test_literals_round_trip_hostile_strings(): void
    {
        foreach (["it's", 'back\\slash', '?> <?php system("id"); ?>', "{\$x} \${y} \n\t", '"; exit; //'] as $value) {
            $this->assertSame($value, eval('return '.Php::str($value).';'));
            $this->assertSame(['k' => [$value, 1, true, null]], eval('return '.Php::val(['k' => [$value, 1, true, null]]).';'));
        }
    }

    public function test_spec_text_cannot_inject_code_into_generated_files(): void
    {
        $data = Yaml::parseFile(self::spec('product.yaml'));
        $data['label'] = ['singular' => "P'); system('id'); //", 'plural' => '*/ ?><?php system("id");'];
        $data['fields'][1]['label'] = "Title */ ?> <?php echo 'x';";
        $data['fields'][8]['options'] = ['goods' => "G'oods \$x", 'service' => 'S"rv'];
        $base = sys_get_temp_dir().'/module-kit-inject-'.bin2hex(random_bytes(4));
        mkdir($base.'/bootstrap', 0700, true);
        file_put_contents($base.'/bootstrap/providers.php', "<?php\n\nreturn [];\n");
        file_put_contents($base.'/spec.yaml', Yaml::dump($data, 8));
        (new SpecLoader)->load($base.'/spec.yaml');
        $original = $this->app->basePath();
        $this->app->setBasePath($base);
        try {
            $this->artisan('esol:make-module', ['spec' => $base.'/spec.yaml'])->assertSuccessful();
        } finally {
            $this->app->setBasePath($original);
        }

        foreach ((new \Illuminate\Filesystem\Filesystem)->allFiles($base.'/app') as $file) {
            $code = $file->getContents();
            exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file->getPathname()).' 2>&1', $out, $status);
            $this->assertSame(0, $status, $file->getRelativePathname().': '.implode("\n", $out));
            // Every "system" occurrence is inside a string literal or a comment, never a call.
            foreach (token_get_all($code) as $token) {
                if (is_array($token) && $token[0] === T_STRING) {
                    $this->assertNotSame('system', strtolower($token[1]), $file->getRelativePathname());
                }
            }
        }
        (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($base);
    }
}
