<?php

use App\Models\Family;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

// 保護者ダミーユーザの作成
function createManagedFamily(string $familyCode = '31415926'): array
{
    $owner = User::factory()->create([
        'role' => 'parent',
        'email' => 'owner-'.$familyCode.'@gmail.com',
    ]);
    $family = Family::create([
        'owner_user_id' => $owner->id,
        'family_code' => $familyCode
    ]);
    $owner->update(['family_id' => $family->id]);

    return [$owner, $family];
}

// 家族アカウント作成の家族認証に関するテスト
it('lists only users from the authenticated parents family', function () {
    // 保護者1 ダミーユーザ
    [$owner, $family] = createManagedFamily('31415926');
    // お子様ダミーユーザ
    User::factory()->create([
        'family_id' => $family->id,
        'email' => null,
        'login_id' => 'family-child',
        'role' => 'child',
        'name' => '家族の子ども',
    ]);

    // 保護者2 ダミーユーザ
    [$otherOwner] = createManagedFamily('27182818');

    // 家族アカウント作成画面でデータが正常に反映されるか
    $this->actingAs($owner)
        ->get(route('parent.family-account.index'))
        ->assertOk()
        ->assertSee('家族の子ども')
        ->assertSee('family-child')
        ->assertSee('保護者')
        ->assertSee('子ども')
        // 他の家族のデータが反映されていないか
        ->assertDontSee($otherOwner->name);
});

// 保護者ユーザ追加の認証に関するテスト
it('adds a parent to the authenticated family', function () {
    // 保護者ダミーユーザの作成
    [$owner, $family] = createManagedFamily();

    // 正常に保護者ユーザが追加登録されているか
    $this->actingAs($owner)
        ->post(route('parent.family-account.parents.store'), [
            'name' => '追加保護者',
            'email' => 'second-parent@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
        ->assertRedirect(route('parent.family-account.index'))
        ->assertSessionHas('success', '保護者を追加しました。');

    // メアドが一致しなければ404エラー
    $account = User::where('email', 'second-parent@example.com')->firstOrFail();

    // 作成した追加保護者データが一致しているか
    expect($account->family_id)->toBe($family->id)
        ->and($account->role)->toBe('parent')
        ->and($account->login_id)->toBeNull()
        ->and(Hash::check('password123', $account->password))->toBeTrue();
});

// 家族アカウントのアカウント情報表示に関するテスト
it('shows role-specific login fields and profile images in the account list', function () {
    // 保護者ダミーユーザの作成
    [$owner, $family] = createManagedFamily();

    // 保護者ダミーユーザの変更
    $owner->update([
        'email' => 'owner@example.com',
        'login_id' => null,
        'profile_image' => 'profile-images/parent.jpg',
    ]);
    // お子様ダミーユーザ
    User::factory()->create([
        'family_id' => $family->id,
        'name' => '画像なしのお子様',
        'email' => null,
        'login_id' => 'child-image-test',
        'profile_image' => null,
        'role' => 'child',
    ]);

    // アカウント情報が正しく表示されているか
    $this->actingAs($owner)
        ->get(route('parent.family-account.index'))
        ->assertOk()
        ->assertSee('storage/profile-images/parent.jpg', false)
        ->assertSee('images/default-profile.svg', false)
        ->assertSee('メールアドレス：owner@example.com')
        ->assertSee('ログインID：child-image-test')
        ->assertSee('お子様')
        ->assertDontSee('id="account-'.$owner->id.'-login-id"', false);
});

// 家族アカウントのパスワードの文字数に関するテスト
it('accepts only passwords between 8 and 15 characters for new family accounts', function (string $routeName, array $identity, int $length, bool $valid) {
    // 保護者ダミーユーザの作成
    [$owner] = createManagedFamily((string) random_int(10000000, 99999999));
    // パスワードを入力する際のaの数
    $password = str_repeat('a', $length);

    // 保護者アカウントの入力欄に記入
    $response = $this->actingAs($owner)->post(route($routeName), array_merge([
        'name' => '文字数テスト',
        'password' => $password,
        'password_confirmation' => $password,
    ], $identity));

    // 正常にアカウント作成できるか？
    if ($valid) {
        $response->assertSessionHasNoErrors()
                ->assertRedirect(route('parent.family-account.index'));
    // バリデーションエラーが表示されるか
    } else {
        $response->assertSessionHasErrors('password');
    }
    // パスワードが8文字から15文字以内ならtrue、それ以外ならfalse
})->with([
    '保護者・7文字' => ['parent.family-account.parents.store', ['email' => 'parent7@example.com'], 7, false],
    '保護者・8文字' => ['parent.family-account.parents.store', ['email' => 'parent8@example.com'], 8, true],
    '保護者・15文字' => ['parent.family-account.parents.store', ['email' => 'parent15@example.com'], 15, true],
    '保護者・16文字' => ['parent.family-account.parents.store', ['email' => 'parent16@example.com'], 16, false],
    'お子様・7文字' => ['parent.family-account.children.store', ['login_id' => 'child7'], 7, false],
    'お子様・8文字' => ['parent.family-account.children.store', ['login_id' => 'child8'], 8, true],
    'お子様・15文字' => ['parent.family-account.children.store', ['login_id' => 'child15'], 15, true],
    'お子様・16文字' => ['parent.family-account.children.store', ['login_id' => 'child16'], 16, false],
]);

// 家族アカウントのメアドとログインidの管理に関するテスト
it('uses email for managed parents and family code with login id for managed children', function () {
    // 保護者ダミーユーザと家族コードの作成
    [$owner, $family] = createManagedFamily('24681357');

    // 保護者ダミーユーザの追加できるか
    $this->actingAs($owner)->post(route('parent.family-account.parents.store'), [
        'name' => 'ログイン保護者',
        'email' => 'managed-parent@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertSessionHasNoErrors();

    // お子様ダミーユーザの追加
    $this->actingAs($owner)->post(route('parent.family-account.children.store'), [
        'name' => 'ログインお子様',
        'login_id' => 'managed-child',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertSessionHasNoErrors();

    // 追加したダミーユーザでログアウトできるか
    Auth::logout();

    // 追加した保護者ダミーユーザでログインできるか
    $this->post('/parent/login', [
        'email' => 'managed-parent@example.com',
        'password' => 'password123',
    ])->assertRedirect(route('parent.children.index'));
    expect(Auth::user()->role)->toBe('parent');

    // 追加したダミーユーザでログアウトできるか
    Auth::logout();

    // 追加したお子様ダミーユーザでログインできるか
    $this->post(route('child.login.store'), [
        'family_code' => $family->family_code,
        'login_id' => 'managed-child',
        'password' => 'password123',
    ])->assertRedirect(route('child.home'));
    expect(Auth::user()->role)->toBe('child');
});

// 家族アカウントのお子様ユーザ追加に関するテスト
it('adds a child without an email address', function () {
    // 保護者ダミーユーザの作成
    [$owner, $family] = createManagedFamily();

    // お子様ダミーユーザの追加
    $this->actingAs($owner)
        ->post(route('parent.family-account.children.store'), [
            'name' => '追加子ども',
            'login_id' => 'new-child',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
        ->assertRedirect(route('parent.family-account.index'));

    // Userテーブルに反映されているか
    $this->assertDatabaseHas('users', [
        'family_id' => $family->id,
        'name' => '追加子ども',
        'email' => null,
        'login_id' => 'new-child',
        'role' => 'child',
    ]);
});

// 家族内外のお子様login_idの重複に関するテスト
it('rejects a duplicate login id in the same family but allows it in another family', function () {
    // 保護者ダミーユーザ
    [$owner, $family] = createManagedFamily('12344321');
    // お子様ダミーユーザ
    User::factory()->create([
        'family_id' => $family->id,
        'email' => null,
        'login_id' => 'shared-login',
        'role' => 'child',
    ]);

    // 兄弟間でlogin_idが重複したお子様を追加
    $this->actingAs($owner)
        ->post(route('parent.family-account.children.store'), [
            'name' => '重複する子ども',
            'login_id' => 'shared-login',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
        // バリデーションエラーが発生するかテスト
        ->assertSessionHasErrors('login_id');

    // 別の家族の保護者ダミーユーザの作成
    [$otherOwner, $otherFamily] = createManagedFamily('56788765');
    // お子様のダミーユーザを追加
    $this->actingAs($otherOwner)
        ->post(route('parent.family-account.children.store'), [
            'name' => '別家族の子ども',
            // 最初に作成した家族のお子様のlogin_idと重複して作成
            'login_id' => 'shared-login',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
        // バリデーションエラーが発生されないかテスト
        ->assertSessionHasNoErrors();

    // 別々の家族に同じログインidが2件あるか
    expect(User::where('login_id', 'shared-login')->count())->toBe(2)
        ->and(User::where('family_id', $otherFamily->id)
        ->where('login_id', 'shared-login')
        ->exists()
        )->toBeTrue();
});

// 家族アカウントのデータ更新に関するテスト
it('updates a family account without changing its role', function () {
    // 保護者ダミーユーザ
    [$owner, $family] = createManagedFamily();
    // お子様ダミーユーザの作成
    $child = User::factory()->create([
        'family_id' => $family->id,
        'email' => null,
        'login_id' => 'before-login',
        'role' => 'child',
    ]);

    // お子様ダミーユーザのデータの更新が正常かテスト
    $this->actingAs($owner)
        ->put(route('parent.family-account.update', $child), [
            'name' => '更新した子ども',
            'login_id' => 'after-login',
            'password' => '',
            'password_confirmation' => '',
        ])
        ->assertRedirect(route('parent.family-account.index'));

    // 更新したお子様のデータが一致しているかテスト
    expect($child->fresh()->name)->toBe('更新した子ども')
        ->and($child->fresh()->login_id)->toBe('after-login')
        ->and($child->fresh()->role)->toBe('child');
});

// 家族アカウントのパスワードの文字数に関するテスト
it('accepts only passwords between 8 and 15 characters when updating either role', function (string $role, int $length, bool $valid) {
    // 保護者ダミーユーザ
    [$owner, $family] = createManagedFamily();
    // アカウント作成
    $account = User::factory()->create([
        'family_id' => $family->id,
        'email' => $role === 'parent' ? "update-{$role}-{$length}@example.com" : null,
        'login_id' => $role === 'child' ? "update-{$role}-{$length}" : null,
        'role' => $role,
    ]);

    // パスワードの文字数
    $password = str_repeat('b', $length);
    // 保護者 or お子様
    $identity = $role === 'parent'
        ? ['email' => "updated-{$role}-{$length}@example.com"]
        : ['login_id' => "updated-{$role}-{$length}"];

    // 家族アカウントの更新
    $response = $this->actingAs($owner)->put(route('parent.family-account.update', $account),
        array_merge([
            'name' => '更新文字数テスト',
            'password' => $password,
            'password_confirmation' => $password,
        ], $identity
    ));

    // 正常にアカウントの作成ができるか
    if ($valid) {
        $response->assertSessionHasNoErrors();
        expect(Hash::check($password, $account->fresh()->password))->toBeTrue();
    // エラーの時バリデーションエラーが表示されるか
    } else {
        $response->assertSessionHasErrors('password');
    }
    // パスワード入力文字が8~15文字以内はtrue、それ以外はfalse
})->with([
    '保護者更新・7文字' => ['parent', 7, false],
    '保護者更新・8文字' => ['parent', 8, true],
    '保護者更新・15文字' => ['parent', 15, true],
    '保護者更新・16文字' => ['parent', 16, false],
    'お子様更新・7文字' => ['child', 7, false],
    'お子様更新・8文字' => ['child', 8, true],
    'お子様更新・15文字' => ['child', 15, true],
    'お子様更新・16文字' => ['child', 16, false],
]);

// Ajaxを使用した家族アカウントの削除に関するテスト
it('deletes a removable family account through an ajax request', function () {
    // 保護者ダミーユーザ
    [$owner, $family] = createManagedFamily();
    // お子様ダミーユーザ
    $child = User::factory()->create([
        'family_id' => $family->id,
        'email' => null,
        'login_id' => 'delete-child',
        'role' => 'child',
    ]);

    // 正常にアカウントが削除されているか
    $this->actingAs($owner)
        ->deleteJson(route('parent.family-account.destroy', $child))
        ->assertOk()
        ->assertJsonPath('message', '家族アカウントを削除しました。');

    // 論理削除ができているか
    $this->assertSoftDeleted('users', ['id' => $child->id]);
});

// ログイン中のユーザと家族代表の保護者アカウントの削除に関するテスト
it('forbids deleting the logged in user and the family owner', function () {
    // 家族代表保護者ダミーユーザの作成
    [$owner, $family] = createManagedFamily();
    // 保護者2 ダミーユーザ
    $secondParent = User::factory()->create([
        'family_id' => $family->id,
        'login_id' => 'second-parent-delete-test',
        'role' => 'parent',
    ]);

    // 家族代表保護者ユーザは削除できないか
    $this->actingAs($owner)
        ->deleteJson(route('parent.family-account.destroy', $owner))
        ->assertForbidden();

    // 家族代表保護者ユーザが削除できないかテスト
    $this->actingAs($secondParent)
        ->deleteJson(route('parent.family-account.destroy', $owner))
        ->assertForbidden();

    // ログイン中のユーザアカウントは削除できないかテスト
    $this->actingAs($secondParent)
        ->deleteJson(route('parent.family-account.destroy', $secondParent))
        ->assertForbidden();

    // 家族代表保護者のidと2人目の保護者のidのデータは一致するか
    expect(User::whereKey($owner->id)->exists())->toBeTrue()
        ->and(User::whereKey($secondParent->id)->exists())->toBeTrue();
});

// 他のアカウントデータの更新、削除に関するテスト
it('forbids editing and deleting an account from another family', function () {
    // 家族代表保護者1 ダミーユーザ
    [$owner] = createManagedFamily('90909090');

    // 家族代表保護者 2ダミーユーザ
    [$otherOwner] = createManagedFamily('80808080');

    // 別の家族アカウントのユーザが更新しようとすると403エラー
    $this->actingAs($owner)
        ->put(route('parent.family-account.update', $otherOwner), [
            'name' => '不正更新',
            'email' => 'invalid-update@example.com',
            'login_id' => 'invalid-update',
        ])
        ->assertForbidden();

    // 別の家族アカウントのユーザが削除しようとすると403エラー
    $this->actingAs($owner)
        ->deleteJson(route('parent.family-account.destroy', $otherOwner))
        ->assertForbidden();
});
