<?php

use App\Models\Family;
use App\Models\SavingGoal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// ダミーユーザの作成
function createSavingGoalFamily(string $familyCode = '56473829'): array
{
    $parent = User::factory()->create(['role' => 'parent']);
    $family = Family::create(['owner_user_id' => $parent->id, 'family_code' => $familyCode]);
    $parent->update(['family_id' => $family->id]);
    $child = User::factory()->create([
        'family_id' => $family->id,
        'email' => null,
        'login_id' => 'saving-'.$familyCode,
        'role' => 'child',
        'name' => '貯金花子',
        'profile_image' => 'images/default-profile.svg',
    ]);

    return [$parent, $child];
}

// 収支テーブルの新規保存
function addSavingTransaction(User $child, User $creator, string $type, int $amount): void
{
    Transaction::create([
        'user_id' => $child->id,
        'type' => $type,
        'category' => $type === 'income' ? 'allowance' : 'expense',
        'amount' => $amount,
        'title' => '残高計算用',
        'created_by' => $creator->id,
    ]);
}

// 貯金目標未達成の際の画面表示のテスト
it('Failure to meet savings goals', function () {
    // ダミーユーザの作成
    [$parent, $child] = createSavingGoalFamily();

    // 目標金額の新規作成
    SavingGoal::create([
        'user_id' => $child->id,
        'item_name' => '新しいゲーム',
        'target_amount' => 2000,
        'is_completed' => false,
    ]);

    // おこづかい収入データの作成
    addSavingTransaction($child, $parent, 'income', 1500);
    // おこづかい支出データの作成
    addSavingTransaction($child, $child, 'expense', 300);

    // 貯金目標に関するデータが正しく表示できているか
    $this->actingAs($parent)
        ->get(route('parent.savings.show', $child))
        ->assertOk()
        ->assertSee('新しいゲーム')
        ->assertSee('目標金額')
        ->assertSee('2,000円')
        ->assertSee('現在残高')
        ->assertSee('1,200円')
        ->assertSee('達成率')
        ->assertSee('60.0%')
        ->assertSee('style="width: 60%"', false) // プログレスバーの表示
        ->assertSee('目標まで')
        ->assertSee('800円')
        ->assertSee('この画面は確認専用です。貯金目標の登録・変更はお子様画面から行います。');
});

// 貯金目標を達成した際の画面表示のテスト
it('When you reach your savings goal', function () {
    // ダミーユーザの作成
    [$parent, $child] = createSavingGoalFamily();

    // 目標貯金のダミーデータの作成
    SavingGoal::create([
        'user_id' => $child->id,
        'item_name' => '本',
        'target_amount' => 1000,
        'is_completed' => false,
    ]);

    // 収入データの保存
    addSavingTransaction($child, $parent, 'income', 1500);

    // 目標金額が達成した時の
    $this->actingAs($parent)
        ->get(route('parent.savings.show', $child))
        ->assertOk()
        ->assertSee('本')
        ->assertSee('目標金額')
        ->assertSee('1,000円')
        ->assertSee('現在残高')
        ->assertSee('1,500円')
        ->assertSee('達成率')
        ->assertSee('150.0%')
        ->assertSee('style="width: 100%"', false) // プログレスバーの表示
        ->assertSee('目標まで')
        ->assertSee('0円')
        ->assertSee('目標達成！')
        ->assertSee('この画面は確認専用です。貯金目標の登録・変更はお子様画面から行います。');
});

// お子様が貯金目標を設定していないときの画面表示に関するテスト
it('shows guidance when the child has no saving goal', function () {
    // ダミーユーザの作成
    [$parent, $child] = createSavingGoalFamily();

    $this->actingAs($parent)
        ->get(route('parent.savings.show', $child))
        ->assertOk()
        ->assertSee('<span class="child-name">' . e($child->name) . '</span>さんが設定した目標を確認できます。', false)
        ->assertSee($child->profile_image)
        ->assertSee('お子様の貯金の目標はまだ設定されていません')
        ->assertSee("{$child->name}さんが貯金の目標を設定すると、ここに表示されます。");
});

// 貯金目標の保護者閲覧に関するテスト
it('forbids viewing a saving goal for a child in another family', function () {
    // 保護者ダミーユーザ
    [$parent] = createSavingGoalFamily('10101010');
    // よその家の保護者のダミーユーザ
    [, $otherChild] = createSavingGoalFamily('20202020');

    // 保護者がよその家のお子様の貯金目標データの閲覧は不可かテスト
    $this->actingAs($parent)
        ->get(route('parent.savings.show', $otherChild))
        // 403エラーが出力されるか
        ->assertForbidden();
});
