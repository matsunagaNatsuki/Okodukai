<?php

use App\Models\Family;
use App\Models\User;
use App\Models\ParentRegistrationVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use App\Mail\ParentRegistrationCodeMail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// 保護者新規登録画面の表示に関するテスト
it('displays the parent registration form', function () {
    $this->get('/parent/register')
        ->assertOk()
        ->assertSee('保護者新規登録')
        ->assertSee('家族を作成して登録する');
});

// 保護者新規登録処理に関するテスト
it('registers the first parent and family then logs the parent in', function () {
    // テストメールの作成
    Mail::fake();

    // 保護者新規登録のダミーデータの作成
    $response = $this->post(route('parent.register.store'), [
        'name' => '山田 花子',
        'email' => 'parent@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    // 保護者登録テーブルからメアドを取得
    $verification = DB::table('parent_registration_verifications')
                ->where('email', 'parent@example.com',)
                ->first();

    // 仮登録ができているかテスト
    expect($verification)->not->toBeNull();

    // 確認メールが正しく送信されているか
    Mail::assertSent(
        ParentRegistrationCodeMail::class,
        function ($mail) use (&$code) {
            $code = $mail->code;

            // テストメールの送信先
            return $mail->hasTo('parent@example.com');
        }
    );

    // 確認コードの送信処理
    $response = $this->post(
        route('parent.register.verify.store', [
            'token' => $verification->token,
        ]),
        [
            'code' => $code,
        ]
    );

    // 確認メールの認証コードの送信が正常に送信できているかテスト
    $response->assertSessionHasNoErrors();

    // メアドがUserテーブルに新規登録できているか
    $parent = User::where('email', 'parent@example.com')->firstOrFail();
    // 家族テーブルにデータが登録できているか
    $family = Family::firstOrFail();

    // 保護者新規登録後の動作確認
    $response->assertRedirect(route('parent.children.index'))
        ->assertSessionHas('success') // セッションが存在するか
        ->assertSessionHasNoErrors(); // 保護者画面にログインできているか

    // 保護者登録データが正しく登録できてるか
    expect($parent->role)->toBe('parent')
        ->and($parent->family_id)->toBe($family->id)
        ->and($family->owner_user_id)->toBe($parent->id)
        ->and($family->family_code)->toMatch('/^\d{8}$/')
        ->and(Hash::check('password123', $parent->password))->toBeTrue();

    // ユーザの新規登録後、保護者新規登録テーブルが削除できているか
    expect(ParentRegistrationVerification::count())->toBe(0)
        // テーブルに保護者ユーザ情報が登録されているか
        ->and(User::count())->toBe(1)
        ->and(Family::count())->toBe(1);
});

// 保護者新規登録のバリデーションに関するテスト
it('validates parent registration input without creating records', function () {

    // 保護者新規登録のフォーム入力
    $response = $this->from(route('parent.register'))->post(route('parent.register.store'), [
        'name' => '', // 名前空欄
        'email' => 'invalid-email', // メアド形式でない
        'password' => 'password123', // パスワード不一致
        'password_confirmation' => 'different-password',
    ]);

    // バリデーションが表示されるか
    $response->assertRedirect(route('parent.register.store'))
        ->assertSessionHasErrors(['name', 'email', 'password']);

    // テーブルにデータが挿入されていないか
    expect(ParentRegistrationVerification::count())->toBe(0)
        ->and(User::count())->toBe(0)
        ->and(Family::count())->toBe(0);
    // expect(User::count())->toBe(0)
    //     ->and(Family::count())->toBe(0);

    // ユーザがログインできていないか
    $this->assertGuest();
});
