<?php
/**
 * Gyanam Portal — Login Page v3.0.1
 * Premium split-screen layout with natural logo display
 * Deploy probe: 2026-09-20 git auto-deploy check
 */
// Advertise agent-readable resources via RFC 8288 Link headers
header('Link: <https://portal.gyanamindia.com/llms.txt>; rel="describedby"; type="text/markdown", <https://portal.gyanamindia.com/sitemap.xml>; rel="sitemap"; type="application/xml", <https://portal.gyanamindia.com/.well-known/mcp/server-card.json>; rel="service-desc"; type="application/json"');
header('Vary: Accept');

// Serve Markdown representation when an agent explicitly asks for Accept: text/markdown
$acceptHeader = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && stripos($acceptHeader, 'text/markdown') !== false) {
    $llmsPath = __DIR__ . '/llms.txt';
    if (is_file($llmsPath)) {
        header('Content-Type: text/markdown; charset=UTF-8');
        header('Cache-Control: public, max-age=3600');
        readfile($llmsPath);
        exit;
    }
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

startSecureSession();

// Redirect if already logged in
if (isLoggedIn()) {
    redirect(getDashboardURL(getUserRole()));
}

// Get flash error
$error = $_SESSION['login_error'] ?? '';
unset($_SESSION['login_error']);

$csrfToken = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/includes/favicon.php'; ?>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" media="print" onload="this.media='all'">
    <noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap"></noscript>
    <meta name="description" content="Gyanam India Educational Services — Secure Login Portal for Super Admin, DLC Office, and ATC Login users.">
    <link rel="canonical" href="https://portal.gyanamindia.com/">
    <link rel="alternate" type="text/markdown" href="https://portal.gyanamindia.com/llms.txt" title="Gyanam India Portal summary (Markdown)">
    <title>Login — Gyanam India</title>
    <script type="application/ld+json">
    {
      "@context": "https://schema.org",
      "@graph": [
        {
          "@type": ["Organization", "EducationalOrganization", "LocalBusiness"],
          "@id": "https://portal.gyanamindia.com/#organization",
          "name": "Gyanam India Educational Services",
          "legalName": "Gyanam India Educational Services",
          "url": "https://portal.gyanamindia.com/",
          "logo": "https://portal.gyanamindia.com/assets/logo.png",
          "image": "https://portal.gyanamindia.com/assets/logo.png",
          "description": "Gyanam India Educational Services delivers Abacus, Vedic Maths, Phonics, Typing, and IT learning programs through authorised centres across India.",
          "email": "contact@gyanamindia.com",
          "telephone": "+919860003525",
          "address": {
            "@type": "PostalAddress",
            "streetAddress": "D16, 18, 20, Golani Market",
            "addressLocality": "Jalgaon",
            "addressRegion": "Maharashtra",
            "postalCode": "425001",
            "addressCountry": "IN"
          },
          "contactPoint": [
            {
              "@type": "ContactPoint",
              "contactType": "customer support",
              "email": "contact@gyanamindia.com",
              "telephone": "+919860003525",
              "areaServed": "IN",
              "availableLanguage": ["English", "Hindi", "Marathi"]
            },
            {
              "@type": "ContactPoint",
              "contactType": "customer support",
              "telephone": "+919370982117",
              "areaServed": "IN",
              "availableLanguage": ["English", "Hindi", "Marathi"]
            }
          ],
          "openingHoursSpecification": [
            {
              "@type": "OpeningHoursSpecification",
              "dayOfWeek": ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"],
              "opens": "10:00",
              "closes": "18:00"
            }
          ],
          "sameAs": [
            "https://www.gyanamindia.com",
            "https://exam.gyanamindia.com"
          ]
        },
        {
          "@type": "WebSite",
          "@id": "https://portal.gyanamindia.com/#website",
          "url": "https://portal.gyanamindia.com/",
          "name": "Gyanam India Operations Portal",
          "inLanguage": "en-IN",
          "publisher": { "@id": "https://portal.gyanamindia.com/#organization" }
        },
        {
          "@type": "WebPage",
          "@id": "https://portal.gyanamindia.com/#webpage",
          "url": "https://portal.gyanamindia.com/",
          "name": "Login — Gyanam India Educational Services",
          "description": "Secure operations login portal for Head Office, DLC Office, ATC Centre, and Training users.",
          "inLanguage": "en-IN",
          "isPartOf": { "@id": "https://portal.gyanamindia.com/#website" },
          "about": { "@id": "https://portal.gyanamindia.com/#organization" }
        }
      ]
    }
    </script>
    <!-- deploy-probe: 2026-09-20-v3.0.1 -->
    <link rel="stylesheet" href="assets/css/global.css">
    <link rel="stylesheet" href="assets/css/login.css?v=<?= (int)@filemtime(__DIR__ . '/assets/css/login.css') ?>">
    
</head>
<body>

<div class="login-wrapper">
    <svg class="login-curve-def" aria-hidden="true" width="0" height="0">
        <defs>
            <clipPath id="loginCurve" clipPathUnits="objectBoundingBox">
                <path d="M0,0 H0.84 C1.04,0.2 1.04,0.8 0.84,1 H0 Z"/>
            </clipPath>
        </defs>
    </svg>

    <!-- ── Left Panel: Brand Showcase ── -->
    <div class="login-left">
        <div class="edu-carousel" aria-hidden="true">
            <div class="edu-slide is-on"><picture><source type="image/webp" srcset="assets/login/edu-abacus.webp?v=2"><img src="assets/login/edu-abacus.jpg?v=2" alt="" width="1280" height="720" fetchpriority="high" decoding="async"></picture></div>
            <div class="edu-slide"><picture><source type="image/webp" srcset="assets/login/edu-vedic.webp?v=2"><img src="assets/login/edu-vedic.jpg?v=2" alt="" width="1280" height="720" loading="lazy" decoding="async"></picture></div>
            <div class="edu-slide"><picture><source type="image/webp" srcset="assets/login/edu-reading.webp?v=2"><img src="assets/login/edu-reading.jpg?v=2" alt="" width="1280" height="720" loading="lazy" decoding="async"></picture></div>
            <div class="edu-slide"><picture><source type="image/webp" srcset="assets/login/edu-computers.webp?v=2"><img src="assets/login/edu-computers.jpg?v=2" alt="" width="1280" height="720" loading="lazy" decoding="async"></picture></div>
        </div>
        <div class="edu-shade"></div>

        <div class="brand-logo">
            <picture><source type="image/webp" srcset="assets/logo-480.webp?v=1"><img src="assets/logo-480.png?v=1" alt="Gyanam India" width="827" height="327" fetchpriority="high" decoding="async"></picture>
        </div>

        <div class="brand-text">
            <h1>Gyanam India</h1>
            <p>Educational Services</p>
        </div>

        <div class="brand-features">
            <div class="brand-feature">
                <div class="brand-feature-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                </div>
                Secured & encrypted portal access
            </div>
            <div class="brand-feature">
                <div class="brand-feature-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                </div>
                Multi-role access management
            </div>
            <div class="brand-feature">
                <div class="brand-feature-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
                </div>
                Real-time student & fee tracking
            </div>
        </div>

        <div class="edu-foot">
            <div class="edu-caption" id="eduCaption">Abacus</div>
            <div class="edu-dots" role="tablist" aria-label="Education programs">
                <button type="button" class="edu-dot is-on" role="tab" aria-selected="true" data-label="Abacus" aria-label="Abacus"></button>
                <button type="button" class="edu-dot" role="tab" aria-selected="false" data-label="Vedic Maths" aria-label="Vedic Maths"></button>
                <button type="button" class="edu-dot" role="tab" aria-selected="false" data-label="Phonics" aria-label="Phonics"></button>
                <button type="button" class="edu-dot" role="tab" aria-selected="false" data-label="IT Learning" aria-label="IT Learning"></button>
            </div>
        </div>
    </div>

    <!-- ── Right Panel: Login Form ── -->
    <main class="login-right">
        <div class="form-container">

            <div class="form-header">
                <h2>Welcome Back 👋</h2>
                <p>Sign in to your account to continue</p>
            </div>

            <!-- Role Selector -->
            <div class="role-selector">
                <button type="button" class="role-btn" data-role="Admin">
                    <span class="role-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 2a5 5 0 0 1 5 5v3a5 5 0 0 1-10 0V7a5 5 0 0 1 5-5z"/>
                            <path d="M6 21v-2a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v2"/>
                        </svg>
                    </span>
                    <span>Head Office</span>
                </button>
                <button type="button" class="role-btn" data-role="DLC Office">
                    <span class="role-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M3 21h18"/>
                            <path d="M9 8h1"/><path d="M9 12h1"/><path d="M9 16h1"/>
                            <path d="M14 8h1"/><path d="M14 12h1"/><path d="M14 16h1"/>
                            <path d="M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16"/>
                        </svg>
                    </span>
                    <span>DLC Login</span>
                </button>
                <button type="button" class="role-btn" data-role="ATC CENTER">
                    <span class="role-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M22 10v6M2 10l10-5 10 5-10 5z"/>
                            <path d="M6 12v5c0 2 2 3 6 3s6-1 6-3v-5"/>
                        </svg>
                    </span>
                    <span>ATC Login</span>
                </button>
                <button type="button" class="role-btn" data-role="Training">
                    <span class="role-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polygon points="5 3 19 12 5 21 5 3"/>
                        </svg>
                    </span>
                    <span>Training</span>
                </button>
            </div>

            <!-- Login Form -->
            <form id="loginForm" class="login-form" action="authenticate.php" method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                <input type="hidden" name="role" id="role" value="">

                <?php if ($error): ?>
                    <div class="alert-error">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="15" y1="9" x2="9" y2="15"/>
                            <line x1="9" y1="9" x2="15" y2="15"/>
                        </svg>
                        <?= sanitize($error) ?>
                    </div>
                <?php endif; ?>

                <div class="form-group">
                    <input type="text" id="username" name="username" placeholder="Username" required autocomplete="username">
                    <span class="input-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                            <circle cx="12" cy="7" r="4"/>
                        </svg>
                    </span>
                </div>

                <div class="form-group">
                    <input type="password" id="password" name="password" placeholder="Password" required autocomplete="current-password">
                    <span class="input-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                        </svg>
                    </span>
                    <button type="button" class="toggle-password" id="togglePassword" aria-label="Toggle password visibility">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                    </button>
                </div>

                <div class="form-extras">
                    <label class="remember-check">
                        <input type="checkbox" name="remember">
                        Remember me
                    </label>
                </div>

                <button type="submit" class="btn-login" id="loginBtn">
                    <span class="btn-text">Sign In</span>
                    <span class="spinner"></span>
                </button>
            </form>

            <div class="login-footer">
                &copy; <?= date('Y') ?> Gyanam India Educational Services
                <div style="margin-top:.55rem;display:flex;flex-wrap:wrap;gap:.35rem .75rem;justify-content:center;font-size:.72rem;line-height:1.4">
                    <a href="about-us" style="color:inherit;text-decoration:underline;text-underline-offset:2px">About</a>
                    <a href="pricing" style="color:inherit;text-decoration:underline;text-underline-offset:2px">Pricing</a>
                    <a href="privacy-policy" style="color:inherit;text-decoration:underline;text-underline-offset:2px">Privacy</a>
                    <a href="terms-and-conditions" style="color:inherit;text-decoration:underline;text-underline-offset:2px">Terms</a>
                    <a href="refund-policy" style="color:inherit;text-decoration:underline;text-underline-offset:2px">Refunds</a>
                    <a href="contact-us" style="color:inherit;text-decoration:underline;text-underline-offset:2px">Contact</a>
                </div>
                <div style="margin-top:.4rem;display:flex;flex-wrap:wrap;gap:.25rem .75rem;justify-content:center;font-size:.71rem;line-height:1.4">
                    <a href="mailto:contact@gyanamindia.com" style="color:inherit;text-decoration:underline;text-underline-offset:2px">contact@gyanamindia.com</a>
                    <a href="tel:+919860003525" style="color:inherit;text-decoration:underline;text-underline-offset:2px">+91 98600 03525</a>
                </div>
            </div>
        </div>
    </main>

</div>

<script src="assets/js/login.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/login.js') ?>"></script>
</body>
</html>
