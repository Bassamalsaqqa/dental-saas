<?php
declare(strict_types=1);

namespace Tests\Support;

/** Run in the caller's guarded tenant or platform fixture. Neither rejected request can save a role. */
trait RoleFormRecovery
{
    private function renderedRoleRevision(string $html): string
    {
        self::assertSame(1, preg_match('/name="record_revision" value="([0-9a-f]{64})"/', $html, $matched));
        return $matched[1];
    }

    private function assertRoleFormRecovery(string $route, int $first, int $second, string $duplicate, int $permission): void
    {
        $render = function (string $path): string {
            $response = $this->withSession()->withHeaders([])->get($path);
            $response->assertOK();
            return html_entity_decode($response->response()->getBody(), ENT_QUOTES|ENT_HTML5, 'UTF-8');
        };
        $post = function (string $path, array $fields): string {
            $hash = service('security')->getHash();
            $response = $this->withSession()->withHeaders([
                'Cookie'=>config('Security')->cookieName.'='.$hash, 'X-CSRF-TOKEN'=>$hash,
            ])->post($path, [config('Security')->tokenName=>$hash] + $fields);
            $response->assertRedirect();
            $url = $response->response()->getHeaderLine('Location');
            self::assertStringStartsWith(base_url(), $url);
            return '/'.ltrim(substr($url, strlen(base_url())), '/');
        };

        $list = $route.'?search='.rawurlencode('طبيب, Doctor (Part-time)').'&status=active&page=2';
        $return = $list.'&record='.$first;
        $edit = '/'.$route.'/'.$first.'/edit';
        $other = '/'.$route.'/'.$second.'/edit';
        $reviewed = $this->renderedRoleRevision($render($edit.'?return_to='.rawurlencode($return)));
        $render($other);
        $data = ['slug'=>$duplicate, 'description'=>"A & B\nC", 'is_active'=>'1', 'is_medical'=>'0',
            'permissions'=>[(string) $permission]];
        $retry = $post('/'.$route.'/'.$first.'/update', $data+['name'=>'Tab A', 'return_to'=>$return, 'record_revision'=>$reviewed]);
        self::assertMatchesRegularExpression('~^'.preg_quote($edit,'~').'\?retry=[0-9a-f]{32}$~D', $retry);
        self::assertStringNotContainsString('value="Tab A"', $render($other));
        $create = $post('/'.$route.'/store', $data+['source_modal'=>'studio_role_create','name'=>'Tab B','return_to'=>$list]);
        self::assertSame('/'.$route, parse_url($create, PHP_URL_PATH));
        parse_str(parse_url($create, PHP_URL_QUERY), $query);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $query['retry']);
        unset($query['retry']);
        self::assertSame($list, $route.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $editor = $render($retry);
        self::assertSame($reviewed, $this->renderedRoleRevision($editor));
        self::assertStringContainsString('value="Tab A"', $editor);
        self::assertStringNotContainsString('value="Tab B"', $editor);
        self::assertStringContainsString('name="return_to" value="'.$return.'"', $editor);
        self::assertStringContainsString('href="#slug"', $editor);
        self::assertStringContainsString(lang('UserRole.roleIdentifierTaken'), $editor);
        self::assertMatchesRegularExpression('/name="permissions\[\]" value="'.$permission.'"[^>]* checked/', $editor);
        self::assertSame(1, preg_match_all('/name="permissions\[\]"[^>]* checked/', $editor));
        self::assertStringContainsString("A & B\nC", $editor);
        $new = $render($create);
        self::assertStringContainsString('value="Tab B"', $new);
        self::assertStringNotContainsString('value="Tab A"', $new);
        self::assertStringContainsString('data-native-errors', $new);
        self::assertStringContainsString('href="#slug"', $new);
    }
}
