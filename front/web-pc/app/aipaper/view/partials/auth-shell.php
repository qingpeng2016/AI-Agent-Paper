<?php
/** @var string $authTitle */
/** @var string|null $authSubtitle */
/** @var string $authHomeHref */
/** @var string $authPortal student|super */
$authSubtitle = $authSubtitle ?? '';
$authHomeHref = $authHomeHref ?? '/student/home/index.html';
$brandLead = $authPortal === 'super'
    ? '学科包、规范模板、额度与开关；运营与学生写作环境隔离。'
    : '选题、综述、实验、写作与审查一体化';
?>
<div class="auth-studio-page">
<aside class="auth-studio-brand">
<div class="auth-studio-brand-bg" aria-hidden="true">
<span class="auth-studio-orb auth-studio-orb-a"></span>
<span class="auth-studio-orb auth-studio-orb-b"></span>
<span class="auth-studio-grid-lines"></span>
</div>
<div class="auth-studio-brand-inner">
<p class="auth-studio-logo"><span class="auth-studio-logo-mark">AIRS</span> AI Research Studio</p>
<h2 class="auth-studio-headline">AI Research Studio</h2>
<p class="auth-studio-lead"><?= htmlspecialchars($brandLead) ?></p>
<ul class="auth-studio-list">
<li><span class="auth-studio-check">✓</span>多阶段协同，产出可核对、可导出的稿件</li>
<li><span class="auth-studio-check">✓</span>文献锁定与左文右证，写作不编造结果数字</li>
<li><span class="auth-studio-check">✓</span>规范清单与核对门禁，导出前可复查</li>
</ul>
<div class="auth-research-illus" aria-hidden="true">
<svg class="auth-research-illus-svg" viewBox="0 0 480 260" fill="none" xmlns="http://www.w3.org/2000/svg">
<ellipse cx="240" cy="248" rx="168" ry="10" fill="rgba(0,0,0,0.12)"/>
<rect x="32" y="198" width="416" height="14" rx="5" fill="rgba(255,255,255,0.2)"/>
<rect x="48" y="206" width="384" height="8" rx="3" fill="rgba(255,255,255,0.1)"/>
<rect x="188" y="192" width="104" height="14" rx="5" fill="rgba(255,255,255,0.28)"/>
<g transform="translate(72 172)">
<rect width="44" height="32" rx="4" fill="rgba(255,255,255,0.35)"/>
<rect x="4" y="-4" width="44" height="32" rx="4" fill="rgba(255,255,255,0.5)"/>
<rect x="8" y="-8" width="44" height="32" rx="4" fill="rgba(255,255,255,0.72)"/>
<rect x="16" y="8" width="26" height="2.5" rx="1.25" fill="#c4b5fd"/>
<rect x="16" y="14" width="22" height="2.5" rx="1.25" fill="#ddd6fe"/>
</g>
<rect x="118" y="28" width="244" height="132" rx="12" fill="rgba(255,255,255,0.96)"/>
<rect x="130" y="40" width="220" height="104" rx="8" fill="#f5f3ff"/>
<rect x="142" y="52" width="88" height="7" rx="3.5" fill="#7c3aed"/>
<rect x="142" y="66" width="196" height="4" rx="2" fill="#c4b5fd"/>
<rect x="142" y="122" width="56" height="10" rx="5" fill="#6366f1" opacity="0.35"/>
<rect x="204" y="176" width="72" height="7" rx="3.5" fill="rgba(255,255,255,0.35)"/>
</svg>
</div>
</div>
</aside>
<main class="auth-studio-main">
<header class="auth-studio-main-top"><a href="<?= htmlspecialchars($authHomeHref) ?>">工作台</a></header>
<div class="auth-studio-main-body">
<h1 class="auth-studio-title"><?= htmlspecialchars($authTitle) ?></h1>
<?php if ($authSubtitle !== ''): ?><p class="auth-studio-subtitle"><?= htmlspecialchars($authSubtitle) ?></p><?php endif; ?>