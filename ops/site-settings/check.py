"""Read-only production drift check. See README.md for runtime privileges."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import subprocess
import sys

HERE = Path(__file__).resolve().parent
CONFIG = HERE.parents[1] / 'config'
OPTIONS = {
    'wordpress': ('template', 'stylesheet', 'blog_public', 'WPLANG', 'timezone_string',
                  'permalink_structure', 'show_on_front', 'page_on_front', 'page_for_posts',
                  'posts_per_page', 'default_comment_status', 'users_can_register'),
    'plugins': ('active_plugins', 'classic-editor-replace', 'classic-editor-allow-users'),
    'widgets': ('sidebars_widgets', 'widget_block', 'widget_text', 'widget_custom_html',
                'widget_nav_menu'),
}
FIELDS = {
    'td_011': (
        'tds_header_style', 'tds_top_bar_template', 'tds_top_menu', 'tds_snap_menu',
        'tds_logo_upload', 'tds_logo_menu_upload', 'tds_footer', 'tds_footer_template',
        'tds_smart_sidebar', 'tds_site_background_image', 'tds_theme_color',
        'tds_home_page_layout', 'tds_category_template', 'tds_category_page_layout',
        'tds_category_sidebar_pos', 'tds_tag_sidebar_pos', 'tds_tag_page_layout',
        'tds_archive_page_layout', 'tds_search_page_layout', 'td_default_site_post_template',
        'tdb_header_template', 'tdb_footer_template', 'tdb_category_template',
        'tdb_404_template', 'tdb_date_template', 'tdb_attachment_template',
        'tdb_author_template', 'tdb_search_template', 'tdb_tag_template',
    ),
    'theme_mods_Newspaper_new': ('nav_menu_locations',),
    'wp_rocket_settings': ('minify_css', 'minify_js', 'defer_all_js', 'delay_js',
                           'lazyload', 'lazyload_iframes', 'cache_mobile'),
    'perfmatters_options': ('disable_emojis', 'disable_embeds', 'disable_heartbeat',
                            'heartbeat_frequency'),
}


def query(prefix):
    if not re.fullmatch(r'[A-Za-z0-9_]+', prefix):
        raise ValueError
    statements = ['START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY']
    for group, names in {**OPTIONS, 'select': FIELDS}.items():
        # All identifiers and option names come from fixed lists or the validated prefix.
        allowed = ','.join(f"'{name}'" for name in names)
        value = 'HEX(option_value)' if group == 'select' else 'SHA2(option_value,256)'
        statements.append(f"""SELECT '{group}',option_name,{value} FROM {prefix}options
            WHERE option_name IN ({allowed})""")
    statements.extend([
        f"""SELECT 'templates',p.ID,SHA2(JSON_ARRAY(p.post_content,m.meta_value),256)
            FROM {prefix}posts p LEFT JOIN {prefix}postmeta m
            ON m.post_id=p.ID AND m.meta_key='tdb_template_type'
            WHERE p.post_type='tdb_templates' AND p.post_status='publish'""",
        f"""SELECT 'menus',p.ID,SHA2(JSON_ARRAY(p.menu_order,p.post_title,p.post_content,
            p.post_excerpt,t.term_id,m.meta_key,m.meta_value),256)
            FROM {prefix}posts p LEFT JOIN {prefix}term_relationships r ON r.object_id=p.ID
            LEFT JOIN {prefix}term_taxonomy t ON t.term_taxonomy_id=r.term_taxonomy_id
            AND t.taxonomy='nav_menu'
            LEFT JOIN {prefix}postmeta m ON m.post_id=p.ID AND m.meta_key IN
            ('_menu_item_type','_menu_item_object','_menu_item_object_id','_menu_item_url',
             '_menu_item_menu_item_parent','_menu_item_classes','_menu_item_target','_menu_item_xfn')
            WHERE p.post_type='nav_menu_item' AND p.post_status='publish'""",
        'ROLLBACK', "SELECT 'end','complete',1",
    ])
    return ';\n'.join(statements) + ';\n'


def read_database():
    path = json.loads((CONFIG / 'site.json').read_text())['paths']['production']
    wp = ['/usr/local/bin/wp', '--path=' + path]
    if pwd.getpwuid(os.geteuid()).pw_name != 'koloda':
        wp = ['sudo', '-n', '-u', 'koloda', '--', *wp]

    def run(*args, sql=''):
        return subprocess.check_output([*wp, *args], input=sql, text=True, cwd='/',
                                       stderr=subprocess.DEVNULL, timeout=30).strip()

    prefix = run('config', 'get', 'table_prefix')
    return run('db', 'query', '--skip-column-names', '--batch', sql=query(prefix))


def selected_fields(name, encoded):
    # Decode in a clean PHP process. Never bootstrap WordPress or instantiate DB classes.
    program = r'''
    set_error_handler(static function () { exit(1); });
    $raw = hex2bin(trim(stream_get_contents(STDIN)));
    $data = unserialize($raw, ['allowed_classes' => false, 'max_depth' => 32]);
    if (!is_array($data) || serialize($data) !== $raw) exit(1);
    $out = [];
    foreach (array_slice($argv, 1) as $key) {
        if (array_key_exists($key, $data)) {
            $out[$key] = hash('sha256', serialize($data[$key]));
        }
    }
    echo json_encode((object)$out, JSON_THROW_ON_ERROR);
    '''
    try:
        return json.loads(subprocess.check_output(
            ['php', '-n', '-r', program, '--', *FIELDS[name]], input=encoded, text=True,
            stderr=subprocess.DEVNULL, timeout=5))
    except subprocess.CalledProcessError:
        raise ValueError from None


def snapshot(rows):
    result = {group: {} for group in OPTIONS}
    records = {'menus': [], 'templates': []}
    lines = rows.strip().splitlines()
    if not lines or lines.pop() != 'end\tcomplete\t1':
        raise ValueError
    for line in lines:
        group, key, value = line.split('\t')
        if group == 'select' and key in FIELDS and key not in result:
            result[key] = selected_fields(key, value)
        elif not re.fullmatch('[a-f0-9]{64}', value):
            raise ValueError
        elif group in OPTIONS and key in OPTIONS[group] and key not in result[group]:
            result[group][key] = value
        elif group in records and re.fullmatch('[0-9]+', key):
            records[group].append((key, value))
        else:
            raise ValueError
    if not result.get('td_011') or 'stylesheet' not in result['wordpress']:
        raise ValueError
    for group, items in records.items():
        data = json.dumps(sorted(items), separators=(',', ':')).encode()
        result[group] = {'count': len({key for key, _ in items}),
                         'sha256': hashlib.sha256(data).hexdigest()}
    return result


def main(args):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--export', action='store_true', help='print sanitized JSON to stdout')
    options = parser.parse_args(args)
    try:
        actual = snapshot(read_database())
        if options.export:
            print(json.dumps(actual, indent=2, sort_keys=True))
            return 0
        expected = json.loads((CONFIG / 'site-settings.json').read_text())
        if not isinstance(expected, dict):
            raise ValueError
        if expected != actual:
            groups = sorted(name for name in (*OPTIONS, *FIELDS, 'menus', 'templates')
                            if expected.get(name) != actual.get(name))
            print('Site settings drift detected in', ', '.join(groups) or 'schema', file=sys.stderr)
            return 1
    except (OSError, KeyError, TypeError, ValueError, subprocess.SubprocessError):
        print('Site settings check failed.', file=sys.stderr)
        return 2
    print('Site settings match.')
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
