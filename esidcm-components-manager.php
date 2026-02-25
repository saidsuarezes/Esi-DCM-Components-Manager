<?php
/**
 * Plugin Name: ESIDCM Components Manager
 * Description: Detecta componentes locales del tema, registra shortcodes dinamicos y muestra una UI de administracion.
 * Version: 0.5.1
 * Author: ESIDCM
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ESIDCM_Components_Manager
{
    private array $components = [];

    public function __construct()
    {
        add_action('init', [$this, 'register_shortcodes']);
        add_action('init', [$this, 'register_block']);
        add_action('admin_menu', [$this, 'register_admin_page']);
        add_action('rest_api_init', [$this, 'register_rest_routes']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueue_editor_component_styles']);
        add_action('admin_post_esidcm_update_component', [$this, 'handle_update_component']);
        add_action('admin_post_esidcm_update_all_components', [$this, 'handle_update_all_components']);
    }

    public function register_shortcodes(): void
    {
        $this->components = $this->scan_components();

        add_shortcode('esidcm_component', [$this, 'render_generic_shortcode']);

        foreach ($this->components as $component_name => $meta) {
            $this->register_component_shortcode('esidcm_' . $component_name, $component_name);
        }
    }

    private function register_component_shortcode(string $tag, string $component_name): void
    {
        if (shortcode_exists($tag)) {
            return;
        }

        add_shortcode($tag, function (array $atts = []) use ($component_name, $tag): string {
                $defaults = [];
                foreach ($this->get_component_props_schema($component_name) as $prop) {
                    $defaults[$prop['name']] = '';
                }
                $atts = shortcode_atts($defaults, $atts, $tag);
                return $this->render_component($component_name, $atts);
            });
    }

    public function render_generic_shortcode(array $atts = []): string
    {
        $component_name = sanitize_key($atts['name'] ?? '');
        if ($component_name === '') {
            return $this->error_box('Debes enviar el atributo name. Ejemplo: [esidcm_component name="card" field_title="..."]');
        }

        unset($atts['name']);
        return $this->render_component($component_name, $atts);
    }

    public function register_block(): void
    {
        if (!function_exists('register_block_type')) {
            return;
        }

        $editor_script = plugins_url('block/editor.js', __FILE__);
        wp_register_script(
            'esidcm-components-block-editor',
            $editor_script,
            ['wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-api-fetch', 'wp-server-side-render'],
            '0.5.1',
            true
        );

        register_block_type(__DIR__ . '/block', [
            'editor_script' => 'esidcm-components-block-editor',
            'render_callback' => [$this, 'render_block'],
        ]);

    }

    public function render_block(array $attributes = []): string
    {
        $component_name = sanitize_key($attributes['componentName'] ?? '');
        if ($component_name === '') {
            return '';
        }

        $props = [];
        $raw_props = $attributes['props'] ?? [];
        if (is_array($raw_props)) {
            foreach ($raw_props as $key => $value) {
                $clean_key = sanitize_key((string) $key);
                if ($clean_key === '') {
                    continue;
                }

                if (is_scalar($value) || $value === null) {
                    $props[$clean_key] = (string) $value;
                }
            }
        }

        return $this->render_component($component_name, $props);
    }

    public function register_rest_routes(): void
    {
        register_rest_route('esidcm-components/v1', '/components', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_get_components'],
            'permission_callback' => function (): bool {
                return current_user_can('edit_posts');
            },
        ]);
    }

    public function enqueue_editor_component_styles(): void
    {
        foreach ($this->scan_components() as $component_name => $meta) {
            if (!file_exists($meta['css'])) {
                // Keep going; some Web Components may only ship JS.
            } else {
                wp_enqueue_style(
                    'esidcm-editor-component-' . $component_name,
                    $this->component_url($component_name, $component_name . '.css'),
                    [],
                    (string) filemtime($meta['css'])
                );
            }

            if (file_exists($meta['js'])) {
                wp_enqueue_script(
                    'esidcm-editor-component-' . $component_name,
                    $this->component_url($component_name, $component_name . '.js'),
                    [],
                    (string) filemtime($meta['js']),
                    true
                );
            }
        }
    }

    public function rest_get_components(WP_REST_Request $request): WP_REST_Response
    {
        $components = [];
        foreach ($this->scan_components() as $name => $meta) {
            $props_schema = $this->get_component_props_schema($name);
            $components[] = [
                'name' => $name,
                'props' => array_map(static function (array $prop): string {
                    return $prop['name'];
                }, $props_schema),
                'prop_schema' => $props_schema,
                'has_html' => file_exists($meta['html']),
                'has_css' => file_exists($meta['css']),
                'has_js' => file_exists($meta['js']),
                'has_yml' => file_exists($meta['yml']),
                'shortcode' => '[esidcm_' . $name . ']',
                'generic_shortcode' => '[esidcm_component name="' . $name . '"]',
            ];
        }

        return new WP_REST_Response([
            'components' => $components,
        ], 200);
    }

    public function register_admin_page(): void
    {
        add_menu_page(
            'ESIDCM Components',
            'ESIDCM Components',
            'manage_options',
            'esidcm-components',
            [$this, 'render_admin_page'],
            'dashicons-screenoptions',
            58
        );
    }

    public function render_admin_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $components = $this->scan_components();
        ?>
        <div class="wrap">
            <h1>ESIDCM Components</h1>
            <p>Componentes detectados en <code><?php echo esc_html($this->get_components_dir()); ?></code>.</p>
            <?php $this->render_admin_notice(); ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin: 16px 0;">
                <input type="hidden" name="action" value="esidcm_update_all_components">
                <?php wp_nonce_field('esidcm_update_all_components'); ?>
                <button type="submit" class="button button-secondary">Actualizar todos (npm update)</button>
                <p style="margin-top: 8px; color: #4b5563;">
                    Recomendado para mantenimiento general. Para control independiente de cada componente, usa "Actualizar componente".
                </p>
            </form>

            <?php if (empty($components)): ?>
                <p>No hay componentes detectados.</p>
            <?php else: ?>
                <table class="widefat striped">
                    <thead>
                    <tr>
                        <th>Componente</th>
                        <th>Props detectadas</th>
                        <th>Shortcodes</th>
                        <th>Estado archivos</th>
                        <th>Actualizacion NPM</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($components as $name => $meta): ?>
                        <?php
                        $props_schema = $this->get_component_props_schema($name);
                        $props = array_map(static function (array $prop): string {
                            return $prop['name'];
                        }, $props_schema);
                        $specific_shortcode = '[esidcm_' . $name . ']';
                        $generic_shortcode = '[esidcm_component name="' . $name . '"]';
                        ?>
                        <tr>
                            <td><strong><?php echo esc_html($name); ?></strong></td>
                            <td>
                                <?php if (empty($props)): ?>
                                    <em>Sin props en .component.yml (o no detectable)</em>
                                <?php else: ?>
                                    <code><?php echo esc_html(implode(', ', $props)); ?></code>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div><code><?php echo esc_html($specific_shortcode); ?></code></div>
                                <div><code><?php echo esc_html($generic_shortcode); ?></code></div>
                            </td>
                            <td>
                                <?php
                                $status = [];
                                $status[] = file_exists($meta['html']) ? 'html:ok' : 'html:falta';
                                $status[] = file_exists($meta['css']) ? 'css:ok' : 'css:falta';
                                $status[] = file_exists($meta['js']) ? 'js:ok' : 'js:opcional';
                                $status[] = file_exists($meta['yml']) ? 'yml:ok' : 'yml:falta';
                                ?>
                                <code><?php echo esc_html(implode(' | ', $status)); ?></code>
                            </td>
                            <td>
                                <?php $pkg = $this->resolve_package_for_component($name); ?>
                                <div style="margin-bottom: 8px;">
                                    <?php if ($pkg === ''): ?>
                                        <em>Sin paquete detectado en package.json</em>
                                    <?php else: ?>
                                        <code><?php echo esc_html($pkg); ?></code>
                                    <?php endif; ?>
                                </div>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <input type="hidden" name="action" value="esidcm_update_component">
                                    <input type="hidden" name="component_name" value="<?php echo esc_attr($name); ?>">
                                    <?php wp_nonce_field('esidcm_update_component_' . $name); ?>
                                    <button type="submit" class="button button-small">Actualizar componente</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <h2 style="margin-top: 24px;">Uso rapido</h2>
            <ol>
                <li>Instala/actualiza un componente en la carpeta <code>components/</code> del tema.</li>
                <li>El shortcode especifico queda disponible como <code>[esidcm_machine-name]</code>.</li>
                <li>Pasa datos como atributos con el mismo nombre de prop: <code>[esidcm_card field_title="..." field_link="..."]</code>.</li>
            </ol>
        </div>
        <?php
    }

    public function handle_update_component(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('No autorizado');
        }

        $component_name = sanitize_key($_POST['component_name'] ?? '');
        if ($component_name === '') {
            $this->redirect_with_notice('error', 'Componente invalido.');
        }

        check_admin_referer('esidcm_update_component_' . $component_name);
        $components = $this->scan_components();
        if (!isset($components[$component_name])) {
            $this->redirect_with_notice('error', 'El componente no existe en components/.');
        }

        $package_name = $this->resolve_package_for_component($component_name);
        if ($package_name === '') {
            $this->redirect_with_notice('error', 'No se detecto paquete para ' . $component_name . ' en package.json.');
        }

        $update_result = $this->run_npm_update($package_name);
        if (!$update_result['ok']) {
            $this->redirect_with_notice('error', 'npm update fallo: ' . $update_result['message']);
        }

        $synced = $this->sync_component_from_package($component_name, $package_name);
        if (!$synced) {
            $this->redirect_with_notice('error', 'Se actualizo NPM pero no se pudo sincronizar el componente a components/.');
        }

        $this->redirect_with_notice('success', 'Componente actualizado: ' . $component_name . ' (' . $package_name . ').');
    }

    public function handle_update_all_components(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('No autorizado');
        }

        check_admin_referer('esidcm_update_all_components');
        $components = $this->scan_components();
        if (empty($components)) {
            $this->redirect_with_notice('warning', 'No hay componentes para actualizar.');
        }

        $update_result = $this->run_npm_update(null);
        if (!$update_result['ok']) {
            $this->redirect_with_notice('error', 'npm update general fallo: ' . $update_result['message']);
        }

        $synced = 0;
        $without_package = 0;
        $without_sync = 0;
        foreach (array_keys($components) as $component_name) {
            $package_name = $this->resolve_package_for_component($component_name);
            if ($package_name === '') {
                $without_package++;
                continue;
            }

            if ($this->sync_component_from_package($component_name, $package_name)) {
                $synced++;
            } else {
                $without_sync++;
            }
        }

        $message = 'Actualizacion global completada. Sincronizados: ' . $synced . '.';
        if ($without_package > 0) {
            $message .= ' Sin paquete detectado: ' . $without_package . '.';
        }
        if ($without_sync > 0) {
            $message .= ' Sin sincronizar: ' . $without_sync . '.';
        }

        $type = $without_sync > 0 ? 'warning' : 'success';
        $this->redirect_with_notice($type, $message);
    }

    private function render_component(string $component_name, array $props): string
    {
        $meta = $this->get_component_meta($component_name);
        $definition = $this->get_component_definition($component_name);

        $this->enqueue_component_assets($component_name, $meta);

        if ($definition['renderer'] === 'web_component') {
            return $this->render_web_component($component_name, $definition['tag'], $props);
        }

        if (!file_exists($meta['html'])) {
            return $this->error_box('No existe la plantilla del componente: ' . $component_name);
        }

        $html = file_get_contents($meta['html']);
        if ($html === false) {
            return $this->error_box('No fue posible leer la plantilla del componente: ' . $component_name);
        }

        $replacements = [];
        foreach ($props as $key => $value) {
            $replacements['{{' . $key . '}}'] = $this->sanitize_prop_value((string) $key, $value);
        }

        return strtr($html, $replacements);
    }

    private function render_web_component(string $component_name, string $tag, array $props): string
    {
        if ($tag === '') {
            $tag = 'esidcm-' . sanitize_key($component_name);
        }

        if (!preg_match('/^[a-z][a-z0-9._-]*-[a-z0-9._-]+$/', $tag)) {
            return $this->error_box('Tag de Web Component invalido para ' . $component_name . ': ' . $tag);
        }

        $attrs = '';
        foreach ($props as $key => $value) {
            $attr_name = sanitize_key((string) $key);
            if ($attr_name === '') {
                continue;
            }

            $sanitized_value = $this->sanitize_prop_value($attr_name, $value);
            $attrs .= ' ' . esc_attr($attr_name) . '="' . esc_attr($sanitized_value) . '"';
        }

        return '<' . esc_html($tag) . $attrs . '></' . esc_html($tag) . '>';
    }

    private function enqueue_component_assets(string $component_name, array $meta): void
    {
        if (file_exists($meta['css'])) {
            wp_enqueue_style(
                'esidcm-component-' . $component_name,
                $this->component_url($component_name, $component_name . '.css'),
                [],
                (string) filemtime($meta['css'])
            );
        }

        if (file_exists($meta['js'])) {
            wp_enqueue_script(
                'esidcm-component-' . $component_name,
                $this->component_url($component_name, $component_name . '.js'),
                [],
                (string) filemtime($meta['js']),
                true
            );
        }
    }

    private function scan_components(): array
    {
        $components = [];
        $dir = $this->get_components_dir();
        if (!is_dir($dir)) {
            return $components;
        }

        $entries = scandir($dir);
        if (!is_array($entries)) {
            return $components;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $component_name = sanitize_key($entry);
            if ($component_name === '') {
                continue;
            }

            $component_dir = $dir . '/' . $entry;
            if (!is_dir($component_dir)) {
                continue;
            }

            $components[$component_name] = [
                'dir' => $component_dir,
                'html' => $component_dir . '/' . $component_name . '.html',
                'css' => $component_dir . '/' . $component_name . '.css',
                'js' => $component_dir . '/' . $component_name . '.js',
                'yml' => $component_dir . '/' . $component_name . '.component.yml',
            ];
        }

        ksort($components);
        return $components;
    }

    private function get_component_meta(string $component_name): array
    {
        $components = $this->scan_components();
        if (isset($components[$component_name])) {
            return $components[$component_name];
        }

        $dir = $this->get_components_dir() . '/' . $component_name;
        return [
            'dir' => $dir,
            'html' => $dir . '/' . $component_name . '.html',
            'css' => $dir . '/' . $component_name . '.css',
            'js' => $dir . '/' . $component_name . '.js',
            'yml' => $dir . '/' . $component_name . '.component.yml',
        ];
    }

    private function get_component_props_schema(string $component_name): array
    {
        $meta = $this->get_component_meta($component_name);
        if (!file_exists($meta['yml'])) {
            return $this->infer_props_schema_from_html($meta['html']);
        }

        $contents = file_get_contents($meta['yml']);
        if ($contents === false) {
            return [];
        }

        $props = [];
        $lines = preg_split('/\R/', $contents);
        if (!is_array($lines)) {
            return [];
        }

        $inside_props = false;
        $current_prop = '';
        foreach ($lines as $line) {
            if (preg_match('/^props:\s*$/', trim($line))) {
                $inside_props = true;
                continue;
            }

            if (!$inside_props) {
                continue;
            }

            if (preg_match('/^\S/', $line)) {
                break;
            }

            if (preg_match('/^\s{2}([a-zA-Z0-9_-]+):\s*$/', $line, $matches)) {
                $current_prop = sanitize_key($matches[1]);
                if ($current_prop !== '') {
                    $props[$current_prop] = [
                        'name' => $current_prop,
                        'type' => $this->guess_prop_type($current_prop, ''),
                    ];
                }
                continue;
            }

            if ($current_prop !== '' && preg_match('/^\s{4}type:\s*([a-zA-Z0-9_-]+)\s*$/', $line, $matches)) {
                $props[$current_prop]['type'] = $this->normalize_prop_type($matches[1], $current_prop);
            }
        }

        if (!empty($props)) {
            return array_values($props);
        }

        return $this->infer_props_schema_from_html($meta['html']);
    }

    private function get_component_definition(string $component_name): array
    {
        $meta = $this->get_component_meta($component_name);
        $default_tag = 'esidcm-' . sanitize_key($component_name);
        $definition = [
            'renderer' => 'template',
            'tag' => $default_tag,
        ];

        if (!file_exists($meta['yml'])) {
            return $definition;
        }

        $contents = file_get_contents($meta['yml']);
        if ($contents === false) {
            return $definition;
        }

        $lines = preg_split('/\R/', $contents);
        if (!is_array($lines)) {
            return $definition;
        }

        foreach ($lines as $line) {
            if (preg_match('/^\s*renderer:\s*([a-zA-Z0-9_-]+)\s*$/', $line, $matches)) {
                $renderer = strtolower(trim($matches[1]));
                if (in_array($renderer, ['web_component', 'template'], true)) {
                    $definition['renderer'] = $renderer;
                }
                continue;
            }

            if (preg_match('/^\s*(custom_element|tag):\s*([a-zA-Z0-9._-]+)\s*$/', $line, $matches)) {
                $tag = strtolower(trim($matches[2]));
                if ($tag !== '') {
                    $definition['tag'] = $tag;
                }
            }
        }

        return $definition;
    }

    private function infer_props_schema_from_html(string $html_path): array
    {
        if (!file_exists($html_path)) {
            return [];
        }

        $html = file_get_contents($html_path);
        if ($html === false) {
            return [];
        }

        preg_match_all('/\{\{\s*([a-zA-Z0-9_-]+)\s*\}\}/', $html, $matches);
        if (empty($matches[1])) {
            return [];
        }

        $props = array_values(array_filter(array_unique(array_map('sanitize_key', $matches[1]))));
        return array_map(function (string $prop_name): array {
            return [
                'name' => $prop_name,
                'type' => $this->guess_prop_type($prop_name, ''),
            ];
        }, $props);
    }

    private function sanitize_prop_value(string $key, mixed $value): string
    {
        $string_value = (string) $value;
        $type = $this->guess_prop_type($key, '');
        if ($type === 'target') {
            return $this->sanitize_target($string_value);
        }
        if ($type === 'image' || $type === 'url') {
            return $this->sanitize_safe_url($string_value);
        }

        return esc_html($string_value);
    }

    private function sanitize_safe_url(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }

        // Allow site-relative and anchor links.
        if (str_starts_with($trimmed, '/') || str_starts_with($trimmed, '#')) {
            return esc_url($trimmed);
        }

        // Allow explicit standard protocols.
        if (preg_match('/^(https?:|mailto:|tel:)/i', $trimmed) === 1) {
            return esc_url($trimmed);
        }

        // Reject plain words like "Ver más" that browsers may coerce into bogus hostnames.
        return '#';
    }

    private function sanitize_target(string $value): string
    {
        return strtolower(trim($value)) === '_blank' ? '_blank' : '_self';
    }

    private function normalize_prop_type(string $raw_type, string $prop_name): string
    {
        $type = strtolower(trim($raw_type));
        if (in_array($type, ['image', 'img', 'media', 'photo', 'picture'], true)) {
            return 'image';
        }
        if (in_array($type, ['url', 'link', 'href'], true)) {
            return 'url';
        }
        if (in_array($type, ['date', 'datetime', 'datetime-local'], true)) {
            return 'date';
        }
        if ($type === 'target') {
            return 'target';
        }
        if (in_array($type, ['string', 'text'], true)) {
            $inferred = $this->guess_prop_type($prop_name, '');
            if (in_array($inferred, ['image', 'url', 'date', 'target'], true)) {
                return $inferred;
            }
            return $type;
        }
        if (in_array($type, ['number', 'boolean', 'bool', 'array', 'object'], true)) {
            return $type;
        }

        return $this->guess_prop_type($prop_name, $type);
    }

    private function guess_prop_type(string $prop_name, string $fallback): string
    {
        $name = strtolower($prop_name);
        if ($name !== '' && preg_match('/(^|_)(alt|label|caption|text)($|_)/', $name)) {
            return 'string';
        }
        if ($name !== '' && preg_match('/(^|_)(image|img|photo|picture|avatar|thumbnail|thumb|logo|icon|banner)($|_)/', $name)) {
            return 'image';
        }
        if ($name !== '' && preg_match('/(^|_)(url|href|src)($|_)|(_url$)|(^|_)link($|_)/', $name)) {
            return 'url';
        }
        if ($name !== '' && preg_match('/(^|_)target($|_)/', $name)) {
            return 'target';
        }
        if ($name !== '' && preg_match('/(^|_)(date|fecha)($|_)/', $name)) {
            return 'date';
        }

        return $fallback !== '' ? strtolower($fallback) : 'text';
    }

    private function get_components_dir(): string
    {
        return trailingslashit(get_stylesheet_directory()) . 'components';
    }

    private function get_theme_dir(): string
    {
        return untrailingslashit(get_stylesheet_directory());
    }

    private function resolve_package_for_component(string $component_name): string
    {
        $package_names = $this->read_theme_package_names();
        if (empty($package_names)) {
            return '';
        }

        $exact = [];
        foreach ($package_names as $package_name) {
            $base = sanitize_key((string) basename(str_replace('\\', '/', $package_name)));
            if ($base === $component_name) {
                $exact[] = $package_name;
            }
        }
        if (count($exact) === 1) {
            return $exact[0];
        }

        foreach ($package_names as $package_name) {
            if (strpos($package_name, '/' . $component_name) !== false) {
                return $package_name;
            }
        }

        return '';
    }

    private function read_theme_package_names(): array
    {
        $package_file = $this->get_theme_dir() . '/package.json';
        if (!file_exists($package_file)) {
            return [];
        }

        $json = file_get_contents($package_file);
        if ($json === false) {
            return [];
        }

        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [];
        }

        $deps = is_array($data['dependencies'] ?? null) ? array_keys($data['dependencies']) : [];
        $dev_deps = is_array($data['devDependencies'] ?? null) ? array_keys($data['devDependencies']) : [];
        $all = array_values(array_unique(array_merge($deps, $dev_deps)));
        sort($all);
        return $all;
    }

    private function run_npm_update(?string $package_name): array
    {
        $theme_dir = $this->get_theme_dir();
        if (!is_dir($theme_dir)) {
            return ['ok' => false, 'message' => 'No existe el directorio del tema.'];
        }

        if ($package_name === null || $package_name === '') {
            $cmd = 'npm update';
        } else {
            if (!preg_match('/^(@[a-z0-9._-]+\/)?[a-z0-9._-]+$/i', $package_name)) {
                return ['ok' => false, 'message' => 'Nombre de paquete invalido.'];
            }
            $cmd = 'npm update ' . escapeshellarg($package_name);
        }

        if (!function_exists('proc_open')) {
            return ['ok' => false, 'message' => 'proc_open no disponible en PHP.'];
        }

        $descriptor = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptor, $pipes, $theme_dir);
        if (!is_resource($process)) {
            return ['ok' => false, 'message' => 'No se pudo iniciar npm.'];
        }

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit_code = proc_close($process);

        if ($exit_code !== 0) {
            $message = trim($stderr !== '' ? $stderr : $stdout);
            return ['ok' => false, 'message' => $message !== '' ? $message : 'Error desconocido en npm update.'];
        }

        return ['ok' => true, 'message' => trim($stdout)];
    }

    private function sync_component_from_package(string $component_name, string $package_name): bool
    {
        $theme_dir = $this->get_theme_dir();
        $package_dir = $theme_dir . '/node_modules/' . $package_name;
        if (!is_dir($package_dir)) {
            return false;
        }

        $source_a = $package_dir . '/' . $component_name;
        $source_b = $package_dir;
        $source = '';

        if (is_dir($source_a) && file_exists($source_a . '/' . $component_name . '.html')) {
            $source = $source_a;
        } elseif (file_exists($source_b . '/' . $component_name . '.html')) {
            $source = $source_b;
        }

        if ($source === '') {
            return false;
        }

        $target = $this->get_components_dir() . '/' . $component_name;
        $this->delete_dir_recursive($target);
        return $this->copy_dir_recursive($source, $target);
    }

    private function copy_dir_recursive(string $source, string $target): bool
    {
        if (!is_dir($source)) {
            return false;
        }

        if (!file_exists($target) && !wp_mkdir_p($target)) {
            return false;
        }

        $items = scandir($source);
        if (!is_array($items)) {
            return false;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $src = $source . '/' . $item;
            $dst = $target . '/' . $item;
            if (is_dir($src)) {
                if (!$this->copy_dir_recursive($src, $dst)) {
                    return false;
                }
                continue;
            }

            if (!@copy($src, $dst)) {
                return false;
            }
        }

        return true;
    }

    private function delete_dir_recursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->delete_dir_recursive($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    private function render_admin_notice(): void
    {
        $notice = sanitize_key($_GET['esidcm_notice'] ?? '');
        $message = wp_unslash($_GET['esidcm_message'] ?? '');
        if ($notice === '' || $message === '') {
            return;
        }

        $class = 'notice-info';
        if ($notice === 'success') {
            $class = 'notice-success';
        } elseif ($notice === 'error') {
            $class = 'notice-error';
        } elseif ($notice === 'warning') {
            $class = 'notice-warning';
        }

        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }

    private function redirect_with_notice(string $type, string $message): void
    {
        $url = add_query_arg([
            'page' => 'esidcm-components',
            'esidcm_notice' => sanitize_key($type),
            'esidcm_message' => $message,
        ], admin_url('admin.php'));

        wp_safe_redirect($url);
        exit;
    }

    private function component_url(string $component_name, string $filename): string
    {
        return trailingslashit(get_stylesheet_directory_uri()) . 'components/' . rawurlencode($component_name) . '/' . rawurlencode($filename);
    }

    private function error_box(string $message): string
    {
        return '<div style="border:1px solid #ef4444;background:#fef2f2;color:#991b1b;padding:12px;border-radius:8px;">' . esc_html($message) . '</div>';
    }
}

new ESIDCM_Components_Manager();
