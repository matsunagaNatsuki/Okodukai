<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

// 保護者ログイン画面が正常に表示されているかのテスト
it('displays the parent login form', function () {
    $this->get('/parent/login')
        ->assertOk()
        ->assertSee('保護者ログイン')
        ->assertSee('メールアドレスを保存する');
});

// 保護者ログインのセッションに関するテスト
it('logs in a parent using session authentication', function () {
    $parent = User::factory()->create([
        'email' => 'parent@example.com',
        'password' => Hash::make('password123'),
        'role' => 'parent',
    ]);

    // ログイン前のセッションIDを取得
    $oldSessionId = session()->getId();

    // 保護者ログインフォームの送信
    $response = $this->post('/parent/login', [
        'email' => 'parent@example.com',
        'password' => 'password123',
    ]);

    // お子様一覧にリダイレクトできているか
    $response->assertRedirect(route('parent.children.index'))
        ->assertSessionHas('success', 'ログインしました。');

    // 保護者画面にログインできているか
    $this->assertAuthenticatedAs($parent);
    // ログイン前のセッションIDが削除できているか
    expect(session()->getId())->not->toBe($oldSessionId);
});

// お子様ユーザが保護者ログインできないかテスト
it('does not allow a child to use parent login', function () {
    // お子様ダミーユーザの作成
    User::factory()->create([
        'email' => 'child@example.com',
        'login_id' => 'child01',
        'password' => Hash::make('password123'),
        'role' => 'child',
    ]);

    // お子様ユーザが保護者ログインを実行
    $this->from('/parent/login')->post('/parent/login', [
        'email' => 'child@example.com',
        'password' => 'password123',
    ])->assertRedirect('/parent/login')
        // バリデーションエラーが表示されるか
        ->assertSessionHasErrors('email');

    // ログイン未認証の状態か
    $this->assertGuest();
});

// 保護者ログインにてパスワードのバリデーションに関するテスト
it('shows a clear error when parent credentials are incorrect', function () {
    // 保護者用ダミーユーザの作成
    User::factory()->create([
        'email' => 'parent@example.com',
        'password' => Hash::make('password123'),
        'role' => 'parent',
    ]);

    // 違うパスワードで保護者ログイン実行
    $this->from('/parent/login')->post('/parent/login', [
        'email' => 'parent@example.com',
        'password' => 'wrong-password',
    ])->assertRedirect('/parent/login')
        // バリデーション表示できるか
        ->assertSessionHasErrors([
            'email' => 'メールアドレスまたはパスワードが正しくありません。保護者用アカウントをご確認ください。',
        ]);

    // ログイン未認証か
    $this->assertGuest();
});

// 保護者ログインフォームのメアドの保存ができているか
it('stores the parent email address when requested', function () {
    // 保護者ダミーユーザの作成
    User::factory()->create([
        'email' => 'parent@example.com',
        'password' => Hash::make('password123'),
        'role' => 'parent',
    ]);

    // メアドを保存するcookieが保存されているか
    $this->post('/parent/login', [
        'email' => 'parent@example.com',
        'password' => 'password123',
        'save_email' => '1',
    ])->assertCookie('saved_parent_email');
});

// 保護者画面からログアウトできているかのテスト
it('logs out the authenticated parent and invalidates authentication', function () {
    // 保護者ダミーユーザの作成
    $parent = User::factory()->create(['role' => 'parent']);

    $this->actingAs($parent)
        ->post('/parent/logout')
        ->assertRedirect(route('login'))
        ->assertSessionHas('success', 'ログアウトしました。');

    // ログイン未認証か
    $this->assertGuest();
});
