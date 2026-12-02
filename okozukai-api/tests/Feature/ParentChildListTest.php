<?php

use App\Models\Family;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// ダミーユーザの作成
function createParentWithFamily(string $familyCode): array
{
    $parent = User::factory()->create(['role' => 'parent']);
    $family = Family::create([
        'owner_user_id' => $parent->id,
        'family_code' => $familyCode,
    ]);
    $parent->update(['family_id' => $family->id]);

    return [$parent, $family];
}

// 保護者ユーザとお子様ユーザの認証に関するテスト
it('shows only children in the authenticated parents family', function () {
    // 保護者ダミーユーザ
    [$parent, $family] = createParentWithFamily('11111111');
    // よその家の保護者ダミーユーザ
    [, $otherFamily] = createParentWithFamily('22222222');

    $ownChild = User::factory()->create([
        'family_id' => $family->id,
        'email' => null,
        'login_id' => 'own-child',
        'role' => 'child',
        'name' => '自分の子ども',
    ]);
    User::factory()->create([
        'family_id' => $otherFamily->id,
        'email' => null,
        'login_id' => 'other-child',
        'role' => 'child',
        'name' => '別家族の子ども',
    ]);

    // お子様一覧画面によその子供のデータが反映されていないか
    $this->actingAs($parent)
        ->get('/parent/children')
        ->assertOk()
        ->assertSee('自分の子ども')
        ->assertSee('own-child')
        ->assertSee(route('parent.children.show', $ownChild))
        ->assertDontSee('別家族の子ども')
        ->assertDontSee('other-child');
});

// お子様一覧に保護者の名前が反映されていないか
it('does not include parent users in the child list', function () {
    // 保護者ダミーユーザの作成
    [$parent, $family] = createParentWithFamily('33333333');
    // 2人目の保護者
    User::factory()->create([
        'family_id' => $family->id,
        'role' => 'parent',
        'name' => '二人目の保護者',
    ]);

    // 2人目の保護者ユーザの名前がお子様一覧に反映されていないか
    $this->actingAs($parent)
        ->get('/parent/children')
        ->assertOk()
        ->assertDontSee('二人目の保護者');
});

// 登録しているお子様がいない場合、家族アカウントへ引導する文言があるか
it('shows guidance when the family has no children', function () {
    // 保護者ダミーユーザの作成
    [$parent] = createParentWithFamily('44444444');

    $this->actingAs($parent)
        ->get('/parent/children')
        ->assertOk()
        ->assertSee('家族アカウントからお子様を追加してください');
});

// ログイン中の保護者のお子様管理一覧画面に遷移できるか
it('allows a parent to open a child in the same family', function () {
    // テスト用のストレージを作成
    Storage::fake('public');
    // 画像ファイルの作成
    Storage::disk('public')->put('profile-images/current.jpg', 'image');

    // 保護者ダミーユーザの作成
    [$parent, $family] = createParentWithFamily('55555555');
    // お子様ダミーユーザの作成
    $child = User::factory()->create([
        'family_id' => $family->id,
        'email' => null,
        'login_id' => 'same-family-child',
        'role' => 'child',
        'name' => 'お子様ユーザ',
        'profile_image' => 'profile-images/current.jpg',
    ]);

    // お子様管理ユーザのデータが正常に表示できるか
    $this->actingAs($parent)
        ->get(route('parent.children.show', $child))
        ->assertOk()
        ->assertSee('お子様ユーザ')
        ->assertSee(asset('storage/profile-images/current.jpg'));
});

// 保護者が他のお子様の管理画面にアクセスできないかテスト
it('forbids direct access to a child in another family', function () {
    // 保護者ダミーユーザ
    [$parent] = createParentWithFamily('66666666');
    // よその家の保護者のダミーユーザ
    [, $otherFamily] = createParentWithFamily('77777777');
    // よその家の保護者のお子様ダミーユーザ
    $otherChild = User::factory()->create([
        'family_id' => $otherFamily->id,
        'email' => null,
        'login_id' => 'forbidden-child',
        'role' => 'child',
    ]);

    // よその家の保護者画面にアクセスすると認証エラーが表示されるか
    $this->actingAs($parent)
        ->get(route('parent.children.show', $otherChild))
        ->assertForbidden();
});
