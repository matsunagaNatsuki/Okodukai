<?php

use App\Models\Chore;
use App\Models\Family;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// 家族代表の保護者ダミーユーザの作成
function createChoreFamily(string $familyCode = '12121212'): array
{
    $parent = User::factory()->create(['role' => 'parent']);
    $family = Family::create([
        'owner_user_id' => $parent->id,
        'family_code' => $familyCode,
    ]);
    $parent->update(['family_id' => $family->id]);

    return [$parent, $family];
}

// 違う家族のお手伝い設定の認証に関するテスト
it('shows only chores belonging to the authenticated parents family', function () {
    // 保護者1 ダミーユーザ
    [$parent, $family] = createChoreFamily('12121212');
    // 保護者2 ダミーユーザ
    [$otherParent, $otherFamily] = createChoreFamily('34343434');

    // 保護者1 お手伝い内容
    Chore::create([
        'family_id' => $family->id,
        'chore_name' => '食器洗い',
        'reward_amount' => 100,
        'created_by' => $parent->id,
    ]);
    // 保護者2 お手伝い内容
    Chore::create([
        'family_id' => $otherFamily->id,
        'chore_name' => '別家族の掃除',
        'reward_amount' => 999,
        'created_by' => $otherParent->id,
    ]);

    // 別家族のお手伝い設定が表示されていないかテスト
    $this->actingAs($parent)
        ->get(route('parent.chores-setting.index'))
        ->assertOk()
        ->assertSee('食器洗い')
        ->assertSee('100円')
        ->assertDontSee('別家族の掃除')
        ->assertDontSee('999円');
});

// お手伝い設定の登録に関するテスト
it('creates a chore for the authenticated parents family', function () {
    // 保護者ダミーユーザの作成
    [$parent, $family] = createChoreFamily();

    // お手伝い設定のフォーム送信の動作テスト
    $this->actingAs($parent)
        ->post(route('parent.chores-setting.store'), [
            'chore_name' => 'お風呂掃除',
            'reward_amount' => 200,
        ])
        ->assertRedirect(route('parent.chores-setting.index'))
        ->assertSessionHas('success', 'お手伝い設定を登録しました。');

    // お手伝い設定のテーブルにデータが挿入されているか
    $this->assertDatabaseHas('chores', [
        'family_id' => $family->id,
        'chore_name' => 'お風呂掃除',
        'reward_amount' => 200,
        'created_by' => $parent->id,
    ]);
});

// お手伝い設定のAjaxの更新に関するテスト
it('updates a family chore through an ajax request', function () {
    // 保護者ダミーユーザの作成
    [$parent, $family] = createChoreFamily();
    // お手伝い内容の作成
    $chore = Chore::create([
        'family_id' => $family->id,
        'chore_name' => '掃除',
        'reward_amount' => 100,
        'created_by' => $parent->id,
    ]);

    // Jsonでお手伝い内容を更新できているか
    $this->actingAs($parent)
        ->putJson(route('parent.chores-setting.update', $chore), [
            'chore_name' => 'リビング掃除',
            'reward_amount' => 250,
        ])
        ->assertOk()
        ->assertJsonPath('message', 'お手伝い設定を更新しました。')
        ->assertJsonPath('chore.chore_name', 'リビング掃除')
        ->assertJsonPath('chore.reward_amount_label', '250円');

    // お手伝い設定テーブルにデータが挿入されているか
    $this->assertDatabaseHas('chores', [
        'id' => $chore->id,
        'chore_name' => 'リビング掃除',
        'reward_amount' => 250,
    ]);
});

// お手伝い設定のAjaxによる削除機能に関するテスト
it('deletes a family chore through an ajax request', function () {
    // 保護者ダミーユーザの作成
    [$parent, $family] = createChoreFamily();
    // お手伝い設定のダミーデータ
    $chore = Chore::create([
        'family_id' => $family->id,
        'chore_name' => '玄関掃除',
        'reward_amount' => 150,
        'created_by' => $parent->id,
    ]);

    // Jsonで指定したお手伝い設定の削除ができているか
    $this->actingAs($parent)
        ->deleteJson(route('parent.chores-setting.destroy', $chore))
        ->assertOk()
        ->assertJsonPath('message', 'お手伝い設定を削除しました。');

    // 論理削除ができているか
    $this->assertSoftDeleted('chores', ['id' => $chore->id]);
});

// お手伝い設定のajaxバリデーションに関するテスト
it('returns json validation errors for ajax updates', function () {
    // 保護者ダミーユーザの作成
    [$parent, $family] = createChoreFamily();
    // お手伝い設定ダミーユーザ
    $chore = Chore::create([
        'family_id' => $family->id,
        'chore_name' => '洗濯',
        'reward_amount' => 100,
        'created_by' => $parent->id,
    ]);

    // お手伝い設定のバリデーションが出力されるかテスト
    $this->actingAs($parent)
        ->putJson(route('parent.chores-setting.update', $chore), [
            'chore_name' => '',
            'reward_amount' => 0,
        ])
        // 422エラーが出力されるか
        ->assertUnprocessable()
        // バリデーションエラーが出力されるか
        ->assertJsonValidationErrors(['chore_name', 'reward_amount']);
});

// 違う家族のお手伝い内容が削除されないかテスト
it('forbids editing and deleting chores from another family', function () {
    // 保護者1 ダミーユーザ
    [$parent] = createChoreFamily('56565656');
    // 保護者2 ダミーユーザ
    [$otherParent, $otherFamily] = createChoreFamily('78787878');
    // 保護者2の家族のお手伝い設定
    $otherChore = Chore::create([
        'family_id' => $otherFamily->id,
        'chore_name' => '他家族のお手伝い',
        'reward_amount' => 500,
        'created_by' => $otherParent->id,
    ]);

    // 違う家族でお手伝い設定の更新を行うと403エラーが発生するか
    $this->actingAs($parent)
        ->putJson(route('parent.chores-setting.update', $otherChore), [
            'chore_name' => '不正な更新',
            'reward_amount' => 1,
        ])
        ->assertForbidden();

    // 違う家族でお手伝い設定の削除を行うと403エラーが発生するか
    $this->actingAs($parent)
        ->deleteJson(route('parent.chores-setting.destroy', $otherChore))
        ->assertForbidden();

    // お手伝い設定のテーブルにデータが反映されていないかテスト
    $this->assertDatabaseHas('chores', [
        'id' => $otherChore->id,
        'chore_name' => '他家族のお手伝い',
        'deleted_at' => null,
    ]);
});
