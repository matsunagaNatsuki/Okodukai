<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// 保護者プロフィールの初期画像に関するテスト
it('shows the authenticated parent profile with a default image', function () {
    // プロフィール画像を設定していない保護者ダミーユーザ
    $parent = User::factory()->create([
        'name' => '保護者花子',
        'email' => 'hanako@example.com',
        'role' => 'parent',
        'profile_image' => null,
    ]);

    // ユーザ情報とデフォルト画像が表示されているか
    $this->actingAs($parent)
        ->get(route('parent.profile.edit'))
        ->assertOk()
        ->assertSee('保護者花子')
        ->assertSee('hanako@example.com')
        ->assertSee(asset('images/default-profile.svg'));
});

// プロフィール画像の更新に関するテスト
it('updates the parent name and stores a profile image on the public disk', function () {
    // 画像を保存するテスト用のpublicディスクを作成
    Storage::fake('public');
    // 保護者ダミーユーザの作成
    $parent = User::factory()->create(['role' => 'parent']);

    // プロフィール更新が正しく行われているか
    $this->actingAs($parent)
        ->put(route('parent.profile.update'), [
            'name' => '更新した保護者',
            // 別のダミー画像に変更
            'profile_image' => UploadedFile::fake()->image(
                'avatar.jpg', 500, 500
            )->size(500), // 500KBのダミー画像
        ])
        ->assertRedirect(route('parent.profile.edit'))
        ->assertSessionHas('success', 'プロフィールを更新しました。');

    // DBから最新情報を取得
    $parent->refresh();

    // 変更したプロフィール設定が一致しているか
    expect($parent->name)->toBe('更新した保護者')
                        ->and($parent->profile_image)
                        ->toStartWith('profile-images/');

    // 設定した画像がストレージに入っているか確認
    expect(Storage::disk('public')->exists($parent->profile_image))
                                ->toBeTrue();
    // Storage::disk('public')->assertExists($parent->profile_image);
});

// 保護者プロフィール画像の名前のみ設定した場合のテスト
it('keeps the current image when no new image is uploaded', function () {
    // 画像を保存するテスト用のpublicディスクを作成
    Storage::fake('public');
    // publicディスクにimage画像を保存
    Storage::disk('public')->put('profile-images/current.jpg', 'image');
    // プロフィール画像を設定している保護者ダミーユーザ
    $parent = User::factory()->create([
        'role' => 'parent',
        'profile_image' => 'profile-images/current.jpg',
    ]);

    // 名前のみ正常に変更できるか
    $this->actingAs($parent)
        ->put(route('parent.profile.update'), ['name' => '名前だけ変更'])
        ->assertRedirect(route('parent.profile.edit'));

    // 名前のみ変更しても元々の画像が設定されているか
    expect($parent->fresh()->profile_image)->toBe('profile-images/current.jpg');
    // ストレージ内に画像が保存されているか
    expect(Storage::disk('public')->exists($parent->profile_image))->toBeTrue();
    // Storage::disk('public')->assertExists('profile-images/current.jpg');
});

// プロフィール画像の変更に関するテスト
it('deletes the old managed image after a replacement succeeds', function () {
    // 画像を保存するテスト用のpublicディスクを作成
    Storage::fake('public');
    // publicディスクに画像を保存
    Storage::disk('public')->put('profile-images/old.jpg', 'old-image');
    // 保護者ダミーユーザの作成
    $parent = User::factory()->create([
        'role' => 'parent',
        'profile_image' => 'profile-images/old.jpg',
    ]);

    // プロフィール画像が更新されているか
    $this->actingAs($parent)
        ->put(route('parent.profile.update'), [
        'name' => $parent->name,
        'profile_image' => UploadedFile::fake()
                    ->image('profile_images/new.png')
                    ->size(300),
    ]);
    // dump(Storage::disk('public')->allFiles());

    // 変更前の画像が削除削除されているか
    expect(Storage::disk('public')->exists('profile-images/old.jpg'))->toBeFalse();
    // 更新後のプロフィール画像がpublicディスクにあるか
    expect(Storage::disk('public')->exists($parent->fresh()->profile_image))->toBeTrue();
    // Storage::disk('public')->assertMissing('profile-images/old.jpg');
    // Storage::disk('public')->assertExists($parent->fresh()->profile_image);
});

// プロフィール画像のバリデーションに関するテスト
it('validates profile image type and size', function () {
    // テスト用のpublicディスクの作成
    Storage::fake('public');
    // 保護者ダミーユーザ
    $parent = User::factory()->create(['role' => 'parent']);

    // PDFファイルで画像をアップロードした際のテスト
    $this->actingAs($parent)
        ->from(route('parent.profile.edit'))
        ->put(route('parent.profile.update'), [
            'name' => $parent->name,
            'profile_image' => UploadedFile::fake()
                            ->create('document.pdf', 100, 'application/pdf'),
        ])
        ->assertRedirect(route('parent.profile.edit'))
        // PDFの画像はバリデーションされるか
        ->assertSessionHasErrors('profile_image');

    // 画像ファイルが大きい場合バリデーションエラーが表示されるか
    $this->actingAs($parent)
        ->from(route('parent.profile.edit'))
        ->put(route('parent.profile.update'), [
            'name' => $parent->name,
            // jpg形式のダミー画像
            'profile_image' => UploadedFile::fake()
                            ->image('large.jpg')
                            ->size(2049),
            // 2048KB以上の画像はバリデーションできるか
        ])->assertSessionHasErrors('profile_image');

    // プロフィール画像が更新されていないかテスト
    expect($parent->fresh()->profile_image)->toBeNull();
});
