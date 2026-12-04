<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
start_app_session();
$member = current_member();
page_start('Hosting');
?>
<style>
    .hosting-intro{max-width:760px}
    .hosting-services{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,290px),1fr));gap:16px}
    .hosting-service{display:flex;flex-direction:column;align-items:flex-start;gap:12px;max-width:520px;padding:24px}
    .hosting-service h2,.hosting-service p{margin:0}
    .hosting-service-icon{display:grid;place-items:center;width:48px;height:48px;border-radius:12px;background:var(--violet-soft);color:var(--violet)}
    .hosting-service-icon svg{width:26px;height:26px}
    .hosting-service .actions{margin-top:4px}
</style>
<main>
    <section class="hero home-hero hosting-intro">
        <span class="hero-kicker">Hublist.pl</span>
        <h1>Hosting</h1>
        <p>Wybierz usługę i zamów własny hub Direct Connect.</p>
    </section>
    <section aria-labelledby="hosting-services-heading">
        <h2 id="hosting-services-heading">Dostępne usługi</h2>
        <div class="hosting-services">
            <article class="panel hosting-service">
                <span class="hosting-service-icon" aria-hidden="true"><i data-lucide="server"></i></span>
                <h2>WinVerliHub</h2>
                <p>Zamów osobny hub WinVerliHub na skonfigurowanym serwerze Windows.</p>
                <p class="muted">Zamówienie wymaga zatwierdzonego konta i jest realizowane przez workera. Po instalacji sprawdź połączenie z hubem.</p>
                <?php if ($member === null): ?>
                    <p>Zaloguj się lub utwórz konto, aby zamówić hub.</p>
                    <div class="actions"><a class="button" href="login.php">Zaloguj się</a>
                        <a class="button secondary" href="register.php">Utwórz konto</a></div>
                <?php elseif ($member['status'] !== 'approved'): ?>
                    <p>Twoje konto musi zostać zatwierdzone przez administratora przed zamówieniem huba.</p>
                    <a class="button secondary" href="account.php">Moje konto</a>
                <?php else: ?>
                    <div class="actions"><a class="button" href="winverli_orders.php?view=order">Zamów hub</a>
                        <a class="button secondary" href="winverli_orders.php?view=mine">Moje huby</a></div>
                <?php endif; ?>
            </article>
        </div>
    </section>
</main>
<?php page_end(); ?>
