<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Sealcomms\Laravel\Http\InputNormalizer;
use Sealcomms\Laravel\Tests\TestCase;

final class InputNormalizationTest extends TestCase
{
    protected function tearDown(): void
    {
        TrimStrings::flushState();
        ConvertEmptyStringsToNull::flushState();
        parent::tearDown();
    }

    private function postNote(array $data): array
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/notes', $data);

        return $this->open($login['binding'], $result['sealed'], $result['response'])['data'];
    }

    public function test_decrypted_input_is_trimmed_and_empty_strings_become_null(): void
    {
        $data = $this->postNote([
            'title' => '',
            'body' => "  text \n",
            'tags' => [' a ', '', 'b'],
            'meta' => ['note' => '  x  '],
            'count' => 3,
        ]);

        $this->assertSame(['title' => null, 'body' => 'text', 'tags' => ['a', null, 'b'], 'meta' => ['note' => 'x'], 'count' => 3], $data['input']);
        $this->assertTrue($data['title_is_null']);
    }

    public function test_password_fields_are_never_altered_at_any_depth(): void
    {
        $data = $this->postNote([
            'password' => ' p ',
            'password_confirmation' => '',
            'current_password' => "\tq\t",
            'new_password' => ' n ',
            'profile' => ['password' => '  nested  ', 'name' => ' N '],
        ]);

        $this->assertSame([
            'password' => ' p ',
            'password_confirmation' => '',
            'current_password' => "\tq\t",
            'new_password' => ' n ',
            'profile' => ['password' => '  nested  ', 'name' => 'N'],
        ], $data['input']);
    }

    public function test_login_input_is_normalized_but_password_untouched(): void
    {
        $login = $this->login(['email' => '  user@example.test ', 'password' => ' secret ']);

        $this->assertSame(['email' => 'user@example.test', 'password' => ' secret '], $login['envelope']['data']['input']);
    }

    public function test_the_application_except_lists_and_skip_callbacks_apply(): void
    {
        TrimStrings::except(['raw_note']);
        $data = $this->postNote(['raw_note' => '  keep  ', 'other' => ' trim ']);
        $this->assertSame(['raw_note' => '  keep  ', 'other' => 'trim'], $data['input']);

        ConvertEmptyStringsToNull::skipWhen(static fn ($request): bool => $request->is('api/v1/notes'));
        $data = $this->postNote(['empty' => '']);
        $this->assertSame(['empty' => ''], $data['input']);
    }

    public function test_query_and_get_data_are_left_to_the_bound_query(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes?q=%20x%20', ['ignored' => 'yes']);

        $this->assertSame(['q' => 'x'], $this->open($login['binding'], $result['sealed'], $result['response'])['data']['query']);
    }

    public function test_normalization_is_idempotent_and_uses_the_global_middleware(): void
    {
        $normalizer = $this->app->make(InputNormalizer::class);
        $this->assertSame([TrimStrings::class, ConvertEmptyStringsToNull::class], $normalizer->middleware());

        $request = \Illuminate\Http\Request::create('/x', 'POST', ['a' => ' v ', 'b' => '', 'password' => ' p ']);
        $normalizer->normalize($request, ['password']);
        $once = $request->request->all();
        $normalizer->normalize($request, ['password']);
        $this->assertSame(['a' => 'v', 'b' => null, 'password' => ' p '], $once);
        $this->assertSame($once, $request->request->all());
    }

    public function test_normalizers_can_be_configured_explicitly(): void
    {
        $this->reconfigure(['normalizers' => []]);
        $data = $this->postNote(['title' => ' raw ', 'x' => '']);

        $this->assertSame(['title' => ' raw ', 'x' => ''], $data['input']);
    }
}
