<?php

use App\Models\Chore;
use App\Models\ChoreRecord;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// ダミーデータの作成
function createHistoryFamily(string $familyCode = '10293847'): array
{
    $parent = User::factory()->create(['role' => 'parent']);
    $family = Family::create(['owner_user_id' => $parent->id, 'family_code' => $familyCode]);
    $parent->update(['family_id' => $family->id]);
    $child = User::factory()->create([
        'family_id' => $family->id,
        'email' => null,
        'login_id' => 'history-'.$familyCode,
        'role' => 'child',
    ]);

    // お手伝いの設定の作成
    $chore = Chore::create([
        'family_id' => $family->id,
        'chore_name' => '食器洗い',
        'reward_amount' => 100,
        'created_by' => $parent->id,
    ]);

    return [$parent, $family, $child, $chore];
}

// お手伝い実績と収入のダミーデータの作成
function createLinkedHistory(User $parent, User $child, Chore $chore, array $attributes = []): array
{
    // お手伝い実績データの作成
    $record = ChoreRecord::create(array_merge([
        'user_id' => $child->id,
        'chore_id' => $chore->id,
        'registered_by' => $parent->id,
        'reward_amount' => 100,
        'created_at' => now(),
        // 'performed_at' => '2026-08-01',
    ], $attributes));

    // お手伝いによる収入のデータの作成
    $transaction = Transaction::create([
        'chore_record_id' => $record->id,
        'user_id' => $child->id,
        'type' => 'income',
        'category' => 'chore',
        'amount' => $record->reward_amount,
        'title' => $chore->chore_name,
        'created_by' => $parent->id,
    ]);

    return [$record, $transaction];
}

// お手伝い実績のページネーションに関するテスト
it('shows newest chore records with ten records per page', function () {
    // 保護者とお子様のダミーユーザとお手伝い設定のダミーデータ
    [$parent, , $child, $chore] = createHistoryFamily();

    // 12件のお手伝い実績データの作成
    foreach (range(1, 12) as $day) {
        createLinkedHistory($parent, $child, $chore, [
            'reward_amount' => 100 + $day,
            'created_at' => now(),
            // 'performed_at' => sprintf('2026-08-%02d', $day),
        ]);
    }

    // お手伝い実績画面とお手伝い報酬金額が正しく反映されているか
    $response = $this->actingAs($parent)
            ->get(route('parent.chores.history', $child));
    $response->assertOk()
        ->assertSee(now()->format('Y年n月j日'))
        ->assertSee('+112円');
        // ->assertDontSee('2026年8月1日')

    // 1ページのうち10件のデータのみ表示されているか
    expect($response->viewData('records')->count())->toBe(10)
        ->and($response->viewData('records')->total())->toBe(12);
});

// お手伝い実績のデータ更新に関するテスト
it('updates the chore record and its linked transaction together', function () {
    // ダミーデータの作成
    [$parent, $family, $child, $chore] = createHistoryFamily();
    // お手伝い内容のテストデータ作成
    $newChore = Chore::create([
        'family_id' => $family->id,
        'chore_name' => 'お風呂掃除',
        'reward_amount' => 300,
        'created_by' => $parent->id,
    ]);
    // お手伝い実績と収入のダミーデータ
    [$record, $transaction] = createLinkedHistory($parent, $child, $chore);

    // お手伝い実績の更新処理ができるか
    $this->actingAs($parent)
        ->put(route('parent.chores.history.update', [$child, $record]), [
            'chore_id' => $newChore->id,
            'reward_amount' => 350,
            // 'performed_at' => '2026-08-10',
        ])
        ->assertRedirect(route('parent.chores.history', $child))
        ->assertSessionHas('success', 'お手伝い実績を更新しました。');

        // お手伝い実績更新後のデータが一致しているか
    expect($record->fresh()->chore_id)->toBe($newChore->id)
        ->and($record->fresh()->reward_amount)->toBe(350)
        ->and($transaction->fresh()->amount)->toBe(350)
        ->and($transaction->fresh()->title)->toBe('お風呂掃除');
});

// お手伝い実績の削除に関するテスト
it('deletes the record and soft deletes its linked income transaction', function () {
    // 保護者とお子様ダミーユーザとお手伝い実績のダミーデータの作成
    [$parent, , $child, $chore] = createHistoryFamily();
    // お手伝い実績と収入のダミーデータの作成
    [$record, $transaction] = createLinkedHistory($parent, $child, $chore);

    // お手伝い実績データが正しく削除されているか
    $this->actingAs($parent)
        ->delete(route('parent.chores.history.destroy', [$child, $record]))
        ->assertRedirect(route('parent.chores.history', $child))
        ->assertSessionHas('success', 'お手伝い実績を削除しました。');

    // お手伝い実績データが残っていないか
    $this->assertDatabaseMissing('chore_records', ['id' => $record->id]);
    // 論理削除されていないか
    $this->assertSoftDeleted('transactions', ['id' => $transaction->id]);
});

// お手伝い実績の更新処理のバリデーションエラーに関するテスト
it('rolls back a record update when transaction update fails', function () {
    // 保護者とお子様のダミーユーザとお手伝い実績のダミーデータ
    [$parent, , $child, $chore] = createHistoryFamily();
    // お手伝い実績のダミーデータ
    [$record] = createLinkedHistory($parent, $child, $chore);

    // 収入テーブルを更新する直前に意図的にエラーを出す
    Transaction::updating(fn () => throw new RuntimeException('update failed'));
    $this->withoutExceptionHandling();

    // お手伝い実績の最中にエラーが起きるか
    expect(fn () => $this->actingAs($parent)->put(
        route('parent.chores.history.update', [$child, $record]),
        [
            'chore_id' => $chore->id,
            'reward_amount' => 900,
            'created_at' => now(),
            // 'performed_at' => '2026-08-11'
        ],
    ))->toThrow(RuntimeException::class, 'update failed');

    // お手伝い設定の金額が更新前のままか
    expect($record->fresh()->reward_amount)->toBe(100);
});

// お手伝い実績の家族認証に関するテスト
it('forbids editing a chore record from another family', function () {
    // 保護者のダミーユーザの作成
    [$parent] = createHistoryFamily('11112222');

    // 別の家族のダミーユーザとお手伝い設定
    [$otherParent, , $otherChild, $otherChore] = createHistoryFamily('33334444');
    // 別の家族のお手伝い実績と収入のダミーデータの作成
    [$otherRecord] = createLinkedHistory($otherParent, $otherChild, $otherChore);

    // 別の家族のお手伝い実績を更新すると認証エラーが発生するかテスト
    $this->actingAs($parent)
        ->put(route('parent.chores.history.update', [$otherChild, $otherRecord]), [
            'chore_id' => $otherChore->id,
            'reward_amount' => 999,
            'created_at' => now(),
            // 'performed_at' => '2026-08-10',
        ])
        ->assertForbidden();

    // お手伝い実績が更新されていないか
    expect($otherRecord->fresh()->reward_amount)->toBe(100);
});
