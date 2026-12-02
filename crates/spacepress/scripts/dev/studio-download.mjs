import { subscribe } from 'node:diagnostics_channel';

// Studio reduces a failed fetch to its top-level message. Observe the request in its own Node
// process so the diagnostic identifies the actual URL without duplicating Studio's PHP manifest.
function report(request, reason) {
  if (request.origin !== 'https://appscdn.wordpress.com') return;
  const path = request.path.split('?')[0];
  if (!/^\/(?:downloads\/wordpress-com-studio-php-cli\/|wp-content\/uploads\/\d{4}\/\d{2}\/php-)/.test(path)) return;
  console.error(`Studio PHP download failed (${reason}): ${request.origin}${path}`);
  console.error('Check that Node.js can reach this URL. If your network requires a proxy, use Node.js 22.21+ or 24.5+ with HTTPS_PROXY set to a working HTTP(S) proxy and NODE_USE_ENV_PROXY=1.');
}

subscribe('undici:request:error', ({ request, error }) => report(request, error.code ?? error.message));
subscribe('undici:request:headers', ({ request, response }) => {
  if (response.statusCode >= 400) report(request, `HTTP ${response.statusCode}`);
});
