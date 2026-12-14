<section class="auth-panel">
    <div class="auth-visual">
        <div class="core-ring"><span></span></div>
        <h1>INITIALIZE</h1>
        <p>最初のオペレーターを登録します。</p>
    </div>
    <form class="card auth-card" method="post" action="setup.php" autocomplete="off">
        <h2>初期セットアップ</h2>
        <p class="warning-text">完了後は config/env.php の NETNAVI_ALLOW_WEB_SETUP を false に戻してください。</p>
        <?= csrf_field() ?>
        <label>
            ユーザー名
            <input type="text" name="username" required minlength="3" maxlength="40" pattern="[A-Za-z0-9_.\-]+" autocomplete="username">
        </label>
        <label>
            表示名
            <input type="text" name="display_name" maxlength="80">
        </label>
        <label>
            パスワード（<?= e($passwordMinLength) ?>文字以上）
            <input type="password" name="password" required minlength="<?= e($passwordMinLength) ?>" autocomplete="new-password">
        </label>
        <label>
            パスワード確認
            <input type="password" name="confirm_password" required minlength="<?= e($passwordMinLength) ?>" autocomplete="new-password">
        </label>
        <button class="primary-button" type="submit">初期ユーザーを作成</button>
    </form>
</section>
