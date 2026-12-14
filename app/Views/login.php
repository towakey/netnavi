<section class="auth-panel">
    <div class="auth-visual">
        <div class="core-ring"><span></span></div>
        <h1>NETNAVI</h1>
        <p>Personal Agent System</p>
    </div>
    <form class="card auth-card" method="post" action="login.php" autocomplete="off">
        <h2>オペレーター認証</h2>
        <p class="muted">NETNAVIを起動するにはログインしてください。</p>
        <?= csrf_field() ?>
        <label>
            ユーザー名
            <input type="text" name="username" required maxlength="40" autocomplete="username">
        </label>
        <label>
            パスワード
            <input type="password" name="password" required autocomplete="current-password">
        </label>
        <button class="primary-button" type="submit">ログイン</button>
    </form>
</section>
