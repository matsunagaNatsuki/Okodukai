<?php

use App\Models\Chore;
use App\Models\ChoreRecord;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// ダミーデータの作成
function createChorePerformanceFamily(string $familyCode = '13572468'): array
{
    $parent = User::factory()->create(['role' => 'parent']);
    $family = Family::create([
        'owner_user_id' => $parent->id,
        'family_code' => $familyCode,
    ]);
    $parent->update(['family_id' => $family->id]);
    $child = User::factory()->create([
        'family_id' => $family->id,
        'email' => null,
        'login_id' => 'performance-child-'.$familyCode,
        'role' => 'child',
        'name' => 'お手伝い花子',
    ]);

    // お手伝い内容
    $chore = Chore::create([
        'family_id' => $family->id,
        'chore_name' => '食器洗い',
        'reward_amount' => 120,
        'created_by' => $parent->id,
    ]);

    return [$parent, $family, $child, $chore];
}

// お手伝いの記録の家族認証に関するテスト
it('shows only chore settings from the authenticated parents family', function () {
    // family_id 1
    [$parent, , $child] = createChorePerformanceFamily('13572468');
    // family_id 2
    [$otherParent, $otherFamily] = createChorePerformanceFamily('24681357');
    // family_id 2のお手伝い内容
    Chore::create([
        'family_id' => $otherFamily->id,
        'chore_name' => '別家族のお手伝い',
        'reward_amount' => 999,
        'created_by' => $otherParent->id,
    ]);

    // 別の家族のお手伝いの記録が反映されていないか
    $this->actingAs($parent)
        ->get(route('parent.chores.performance', $child))
        ->assertOk()
        ->assertSee('お手伝い花子')
        ->assertSee('食器洗い')
        ->assertSee('data-reward-amount="120"', false)
        ->assertDontSee('別家族のお手伝い');
});

// お手伝いの記録後のテーブルデータ反映に関するテスト
it('creates a chore record and income transaction atomically', function () {
    // ダミーデータの作成
    [$parent, , $child, $chore] = createChorePerformanceFamily();

    // お手伝い記録のフォーム送信が正常にできているか
    $this->actingAs($parent)
        ->post(route('parent.chores.performance.store', $child), [
            'chore_id' => $chore->id,
            'reward_amount' => 150,
            // 'performed_at' => '2026-08-12',
        ])
        ->assertRedirect(route('parent.chores.performance', $child))
        ->assertSessionHas('success', 'お手伝い実績を登録しました。');

    // お手伝い実績テーブルにデータが反映されているか
    $this->assertDatabaseHas('chore_records', [
        'user_id' => $child->id,
        'chore_id' => $chore->id,
        'registered_by' => $parent->id,
        'reward_amount' => 150,
        // 'performed_at' => '2026-08-12 00:00:00',
    ]);
    // 収支テーブルにデータが反映されているか
    $this->assertDatabaseHas('transactions', [
        'user_id' => $child->id,
        'type' => 'income',
        'category' => 'chore',
        'amount' => 150,
        'title' => '食器洗い',
        'created_by' => $parent->id,
    ]);
});

// ロールバックした際にこれまでのデータの変更に関するテスト
it('rolls back the chore record when transaction creation fails', function () {
    // ダミーデータの作成
    [$parent, , $child, $chore] = createChorePerformanceFamily();

    // 収支テーブルの登録直前に意図的にエラーを出力
    Transaction::creating(fn () => throw new RuntimeException('transaction failed'));
    $this->withoutExceptionHandling();

    // お手伝いの記録直前にエラーを出力
    expect(fn () => $this->actingAs($parent)
        ->post(route('parent.chores.performance.store', $child), [
            'chore_id' => $chore->id,
            'reward_amount' => 150,
            // 'performed_at' => '2026-08-12',
        ]))->toThrow(RuntimeException::class, 'transaction failed');

    // お手伝い実績にデータが反映されているか
    expect(ChoreRecord::count())->toBe(0)
        ->and(Transaction::count())->toBe(0);
});

// お手伝いの記録の認証に関するテスト
it('rejects a chore setting from another family', function () {
    // ダミーユーザ作成
    [$parent, , $child] = createChorePerformanceFamily('11223344');
    // 別家族のお手伝い内容データ
    [, , , $otherChore] = createChorePerformanceFamily('44332211');

    $this->actingAs($parent)
        ->from(route('parent.chores.performance', $child))
        // 別の家族のお手伝い内容を選択
        ->post(route('parent.chores.performance.store', $child), [
            'chore_id' => $otherChore->id,
            'reward_amount' => 500,
            // 'performed_at' => '2026-08-12',
        ])
        ->assertRedirect(route('parent.chores.performance', $child))
        // バリデーションエラーが発生するかテスト
        ->assertSessionHasErrors('chore_id');

    // テーブルにデータが反映されていないか
    expect(ChoreRecord::count())->toBe(0)
        ->and(Transaction::count())->toBe(0);
});

// お手伝いの記録のバリデーションに関するテスト
it('validates the reward and performed date', function () {
    // ダミーデータの作成
    [$parent, , $child, $chore] = createChorePerformanceFamily();

    // お手伝い設定金額を0円の状態にしてフォーム送信
    $this->actingAs($parent)
        ->post(route('parent.chores.performance.store', $child), [
            'chore_id' => $chore->id,
            'reward_amount' => 0,
            // 'performed_at' => 'not-a-date',
        ])
        // バリデーションエラーが発生するかテスト
        ->assertSessionHasErrors('reward_amount');

    // テーブルにデータが反映されていないかテスト
    expect(ChoreRecord::count())->toBe(0)
        ->and(Transaction::count())->toBe(0);
});

// お手伝いの記録のユーザ認証に関するテスト
it('forbids registering performance for a child in another family', function () {
    // 保護者ダミーユーザに対しての家族コードの作成
    [$parent] = createChorePerformanceFamily('55667788');
    // よその子のお子様ユーザとお手伝い内容テストデータの作成
    [, , $otherChild, $otherChore] = createChorePerformanceFamily('88776655');

    // よその子のお手伝いの記録を登録したとき、認証エラーが発生するか
    $this->actingAs($parent)
        ->post(route('parent.chores.performance.store', $otherChild), [
            'chore_id' => $otherChore->id,
            'reward_amount' => 100,
            // 'performed_at' => '2026-08-12',
        ])
        ->assertForbidden();

    expect(ChoreRecord::count())->toBe(0)
        ->and(Transaction::count())->toBe(0);
});
