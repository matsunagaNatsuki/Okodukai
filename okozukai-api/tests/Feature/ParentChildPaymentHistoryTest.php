<?php

use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// 保護者とお子様のダミーユーザの作成
function createPaymentHistoryFamily(string $familyCode = '19283746'): array
{
    $parent = User::factory()->create(['role' => 'parent']);
    $family = Family::create([
        'owner_user_id' => $parent->id,
        'family_code' => $familyCode
    ]);
    $parent->update(['family_id' => $family->id]);
    $child = User::factory()->create([
        'family_id' => $family->id,
        'email' => null,
        'login_id' => 'payment-'.$familyCode,
        'role' => 'child',
        'name' => '支出太郎',
    ]);

    return [$parent, $child];
}

// お子様の支出ダミーデータの作成
function createChildTransaction(User $child, User $creator, array $attributes): Transaction
{
    $transaction = Transaction::create(array_merge([
        'user_id' => $child->id,
        'type' => 'expense',
        'category' => 'expense',
        'amount' => 100,
        'title' => 'お菓子',
        'created_by' => $creator->id,
    ], $attributes));

    // created_atに値があるか確認し、データがあればDBに保存
    if (isset($attributes['created_at'])) {
        $transaction->forceFill([
            'created_at' => $attributes['created_at'],
            'updated_at' => $attributes['created_at'],
        ])->saveQuietly();
    }

    return $transaction;
}

// お子様の収支のデータに関するテスト
it('shows the child name current balance and expense transactions only', function () {
    // 保護者とお子様のダミーユーザの作成
    [$parent, $child] = createPaymentHistoryFamily();
    // お子様のおこづかい入金の作成
    createChildTransaction($child, $parent, [
        'type' => 'income',
        'category' => 'allowance',
        'amount' => 1500,
        'title' => 'おこづかい入金',
    ]);
    // お子様の支出ダミーデータの作成
    createChildTransaction($child, $child, [
        'amount' => 250,
        'title' => '文房具',
        'created_at' => now(),
    ]);

    // お子様が使ったお金を記録した際の保護者画面の動作のテスト
    $this->actingAs($parent)
        ->get(route('parent.child-payment.history', $child))
        ->assertOk()
        ->assertSee('支出太郎さんの現在残高')
        ->assertSee('1,250円')
        ->assertSee(now()->format('Y年n月j日'))
        ->assertSee('文房具')
        ->assertSee('-250円')
        ->assertDontSee('おこづかい入金')
        ->assertDontSee('1500円');
});

// お子様が使用したお金のページネーションに関するテスト
it('orders expenses newest first and paginates by ten', function () {
    // ダミーユーザの作成
    [$parent, $child] = createPaymentHistoryFamily();

    // お子様が使用したお金の12件のダミーデータ
    foreach (range(1, 12) as $day) {
        createChildTransaction($child, $child, [
            'amount' => $day,
            'title' => "支出{$day}",
            'created_at' => now(),
        ]);
    }

    // お子様が使用したお金のデータが反映されているか
    $response = $this->actingAs($parent)
        ->get(route('parent.child-payment.history', $child));

    // 10件目以降のデータは次のページネーション
    $response->assertOk()
        ->assertSee('支出1')
        ->assertDontSee('支出12')
        ->assertDontSee('支出1</strong>', true);

    // ページネーションの数と1件目のデータのtitleが一致しているか？
    expect($response->viewData('transactions')->count())->toBe(10)
        ->and($response->viewData('transactions')->total())->toBe(12)
        ->and($response->viewData('transactions')->first()->title)->toBe('支出1');
});

// お子様が使用した支出のデータが正しく削除されているか
it('excludes another childs expenses and soft deleted transactions', function () {
    // ダミーユーザの作成
    [$parent, $child] = createPaymentHistoryFamily();
    // 兄弟のダミーユーザの作成
    $otherChild = User::factory()->create([
        'family_id' => $parent->family_id,
        'email' => null,
        'login_id' => 'other-payment-child',
        'role' => 'child',
    ]);
    // 兄弟の支出のダミーデータの作成
    createChildTransaction($otherChild, $otherChild, ['title' => '別の子どもの支出']);

    // 最初に作成したお子様の支出のデータを削除
    $deleted = createChildTransaction($child, $child, ['title' => '削除済み支出']);
    $deleted->delete();

    // 削除したお子様の支出データが削除されているか
    $this->actingAs($parent)
        ->get(route('parent.child-payment.history', $child))
        ->assertOk()
        ->assertSee('まだお子様が使用したお金がありません')
        ->assertDontSee('別の子どもの支出')
        ->assertDontSee('削除済み支出');
});

// 別の家族のお子様の支出の履歴の閲覧は不可能か
it('forbids viewing a child payment history from another family', function () {
    // 保護者のダミーデータの作成
    [$parent] = createPaymentHistoryFamily('11113333');
    // 他人のお子様のダミーデータの作成
    [, $otherChild] = createPaymentHistoryFamily('22224444');

    // 保護者が他人のお子様の使用したお金の履歴を閲覧すると認証エラーが発生するか
    $this->actingAs($parent)
        ->get(route('parent.child-payment.history', $otherChild))
        ->assertForbidden();
});
