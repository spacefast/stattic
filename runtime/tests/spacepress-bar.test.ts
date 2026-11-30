import { expect, test } from "bun:test";
import path from "node:path";

const repoRoot = path.resolve(import.meta.dir, "..", "..");
const typedpressPath = path.join(repoRoot, "runtime/engine/wordpress/typedpress.php");

test("spacefast_sp_bar_payload resolves contextual edits, quick-create items, and progressive sections", async () => {
  const script = String.raw`
class WP_Post {
    public int $ID;
    public string $post_type;
    public string $post_name;
    public string $post_title;
    public function __construct(int $id, string $type, string $slug, string $title) {
        $this->ID = $id;
        $this->post_type = $type;
        $this->post_name = $slug;
        $this->post_title = $title;
    }
}

$GLOBALS['test_logged_in'] = true;
$GLOBALS['test_caps'] = [
    'edit_posts' => true,
    'edit_pages' => true,
    'edit_post' => true,
    'read_post' => true,
    'upload_files' => true,
    'edit_theme_options' => true,
    'list_users' => true,
    'manage_options' => true,
];
$GLOBALS['test_posts'] = [
    10 => new WP_Post(10, 'sp_posts', 'hello-world', 'Hello World'),
    20 => new WP_Post(20, 'page', 'about', 'About Us'),
];

function is_user_logged_in(): bool { return (bool) $GLOBALS['test_logged_in']; }
function current_user_can(string $cap, mixed ...$args): bool { return !empty($GLOBALS['test_caps'][$cap]); }
function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }
function home_url(string $path = ''): string { return 'https://blog.example' . $path; }
function get_bloginfo(string $show = ''): string { return 'Acme Blog'; }
function get_option(string $name, mixed $default = false): mixed { return $default; }
function current_theme_supports(string $feature): bool { return $feature === 'block-templates'; }
function url_to_postid(string $url): int {
    return match ($url) {
        'https://blog.example/posts/hello-world' => 10,
        'https://blog.example/about' => 20,
        default => 0,
    };
}
function get_post(int $id): ?WP_Post { return $GLOBALS['test_posts'][$id] ?? null; }
function get_post_type_object(string $type): ?object {
    if ($type === 'page') {
        return (object) [
            'name' => 'page',
            'show_ui' => true,
            'labels' => (object) ['name' => 'Pages', 'singular_name' => 'Page'],
            'cap' => (object) ['edit_posts' => 'edit_pages', 'create_posts' => 'edit_pages'],
        ];
    }
    if ($type === 'sp_posts') {
        return (object) [
            'name' => 'sp_posts',
            'show_ui' => true,
            'labels' => (object) ['name' => 'Posts', 'singular_name' => 'Post'],
            'cap' => (object) ['edit_posts' => 'edit_posts', 'create_posts' => 'edit_posts'],
        ];
    }
    return null;
}
function get_post_types(array $args = [], string $output = 'names'): array {
    return ['page' => get_post_type_object('page'), 'sp_posts' => get_post_type_object('sp_posts')];
}
function wp_count_posts(string $type = 'post'): object {
    return (object) ['publish' => $type === 'page' ? 1 : 0, 'inherit' => 0];
}

require_once $argv[1];

$schema = new class {
    public function collections(): array {
        return [
            'posts' => ['label' => 'Posts', 'wp' => ['postType' => 'sp_posts']],
            'leads' => ['label' => 'Leads', 'columns' => [['type' => 'text']]],
            'secret_logs' => ['label' => 'Logs', 'ui' => ['hidden' => true]],
            'accounts' => ['label' => 'Accounts', 'auth' => true],
        ];
    }
    public function globals(): array {
        return [
            'site_nav' => ['label' => 'Header Nav'],
            'internal' => ['label' => 'Internal', 'ui' => ['hidden' => true]],
        ];
    }
    public function frontend(): string|false|null { return 'app'; }
    public function app(): ?array { return ['routes' => []]; }
};
$plugin = (object) ['schema' => $schema];

$postView = spacefast_sp_bar_payload($plugin, '/posts/hello-world?utm=1');
$pageView = spacefast_sp_bar_payload($plugin, '/about');
$homeView = spacefast_sp_bar_payload($plugin, '/');

$GLOBALS['test_caps']['read_post'] = false;
$unreadablePostView = spacefast_sp_bar_payload($plugin, '/posts/hello-world');
$unreadablePageView = spacefast_sp_bar_payload($plugin, '/about');
$GLOBALS['test_caps']['read_post'] = true;

$managerCanAccess = spacefast_sp_bar_can_access();
$GLOBALS['test_caps'] = [];
$viewerCanAccess = spacefast_sp_bar_can_access();
$GLOBALS['test_logged_in'] = false;
$anonCanAccess = spacefast_sp_bar_can_access();

echo json_encode([
    'managerCanAccess' => $managerCanAccess,
    'viewerCanAccess' => $viewerCanAccess,
    'anonCanAccess' => $anonCanAccess,
    'postCurrent' => $postView['current'],
    'pageCurrent' => $pageView['current'],
    'homeCurrent' => $homeView['current'],
    'unreadablePostCurrent' => $unreadablePostView['current'],
    'unreadablePageCurrent' => $unreadablePageView['current'],
    'editSitePath' => $homeView['editSitePath'],
    'create' => $postView['create'],
    'sections' => $postView['sections'],
]);
`;
  const proc = Bun.spawn(["php", "-r", script, typedpressPath], {
    cwd: repoRoot,
    stderr: "pipe",
    stdout: "pipe",
  });
  const [exitCode, stdout, stderr] = await Promise.all([
    proc.exited,
    new Response(proc.stdout).text(),
    new Response(proc.stderr).text(),
  ]);
  expect(exitCode, stderr).toBe(0);
  const data = JSON.parse(stdout);
  expect(data.managerCanAccess).toBe(true);
  expect(data.viewerCanAccess).toBe(false);
  expect(data.anonCanAccess).toBe(false);
  expect(data.postCurrent).toEqual({
    label: "Edit Post",
    title: "Hello World",
    path: "/wp-admin/new/collections/posts/hello-world",
    kind: "collection",
  });
  expect(data.pageCurrent).toEqual({
    label: "Edit Page",
    title: "About Us",
    path: "/wp-admin/new/types/page/edit/20",
    kind: "post",
  });
  expect(data.homeCurrent).toBeNull();
  expect(data.unreadablePostCurrent).toBeNull();
  expect(data.unreadablePageCurrent).toBeNull();
  expect(data.editSitePath).toBe("/wp-admin/new/design/styles");
  expect(data.create).toEqual([
    { label: "Post", path: "/wp-admin/new/collections/posts/-/new" },
    { label: "Lead", path: "/wp-admin/new/collections/leads/-/new" },
    { label: "Page", path: "/wp-admin/new/types/page/new" },
  ]);
  // Hidden & auth collections and hidden globals are excluded; owned postType sp_posts isn't duplicated.
  expect(data.sections).toEqual([
    {
      id: "content",
      label: "Content",
      items: [
        { label: "Posts", path: "/wp-admin/new/collections/posts", icon: "post" },
        { label: "Pages", path: "/wp-admin/new/types/page/list", icon: "page" },
        { label: "Media", path: "/wp-admin/new/media", icon: "media" },
      ],
    },
    {
      id: "data",
      label: "Data",
      items: [{ label: "Leads", path: "/wp-admin/new/collections/leads", icon: "table" }],
    },
    {
      id: "site",
      label: "Site",
      items: [
        { label: "Styles", path: "/wp-admin/new/design/styles", icon: "design" },
        { label: "Navigation", path: "/wp-admin/new/design/navigation", icon: "nav" },
        { label: "Templates", path: "/wp-admin/new/types/wp_template", icon: "template" },
        { label: "Header Nav", path: "/wp-admin/new/globals/site_nav", icon: "globe" },
      ],
    },
    {
      id: "system",
      label: "System",
      items: [
        { label: "Users", path: "/wp-admin/new/users", icon: "users" },
        { label: "Settings", path: "/wp-admin/new/settings/general", icon: "settings" },
      ],
    },
  ]);
});
