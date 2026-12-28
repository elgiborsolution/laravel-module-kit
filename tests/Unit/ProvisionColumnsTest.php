<?php

namespace ElgiborSolution\ModuleKit\Tests\Unit;

use ElgiborSolution\ModuleKit\Console\MakeModuleCommand;
use ElgiborSolution\ModuleKit\Spec\SpecLoader;
use ElgiborSolution\ModuleKit\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Yaml\Yaml;

/** provision_user is checked against the real users table before anything is written. */
class ProvisionColumnsTest extends TestCase
{
    public function test_starter_users_table_accepts_the_salesman_mapping(): void
    {
        $this->starterUsers();

        $this->assertSame([], MakeModuleCommand::provisionProblems($this->salesman([]), new ProvisionUser));
    }

    public function test_missing_column_and_not_null_columns_from_optional_or_unmapped_fields_fail(): void
    {
        $this->starterUsers();
        $spec = $this->salesman(['username' => 'phone', 'phone_number' => null, 'email' => null], fn (array &$d) => $d['fields'][3]['rules'] = []);

        $this->assertSame([
            "on_approved.provision_user.username: the users table has no column 'username'",
            "on_approved.provision_user: users.email is NOT NULL without a default; map it from a required field",
        ], MakeModuleCommand::provisionProblems($spec, new ProvisionUser));

        $optional = $this->salesman([], fn (array &$d) => $d['fields'][3]['rules'] = []);
        $this->assertSame(
            ["on_approved.provision_user.email: users.email is NOT NULL without a default, but field 'email' is optional; make it required"],
            MakeModuleCommand::provisionProblems($optional, new ProvisionUser),
        );
    }

    public function test_missing_users_table_says_to_migrate(): void
    {
        $this->assertSame(
            ['on_approved.provision_user: table users not found; run php artisan migrate before generating'],
            MakeModuleCommand::provisionProblems($this->salesman([]), new ProvisionUser),
        );
    }

    /** laravel-starter's users table after the laravel-authentication migrations. */
    private function starterUsers(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->integer('roles_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone_number')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->string('tenant_id')->nullable();
            $table->timestamps();
        });
    }

    /**
     * salesman.yaml with provision_user columns changed (null removes one) and an optional edit of the data.
     *
     * @param  array<string, string|null>  $columns
     */
    private function salesman(array $columns, ?callable $edit = null): \ElgiborSolution\ModuleKit\Spec\ModuleSpec
    {
        $data = Yaml::parseFile(self::spec('salesman.yaml'));
        foreach ($columns as $column => $source) {
            if ($source === null) {
                unset($data['on_approved']['provision_user'][$column]);
            } else {
                $data['on_approved']['provision_user'][$column] = $source;
            }
        }
        if ($edit !== null) {
            $edit($data);
        }
        $path = sys_get_temp_dir().'/module-kit-prov-'.bin2hex(random_bytes(4)).'.yaml';
        file_put_contents($path, Yaml::dump($data, 8));
        try {
            return (new SpecLoader)->load($path);
        } finally {
            unlink($path);
        }
    }
}

class ProvisionUser extends Model
{
    protected $table = 'users';
}
