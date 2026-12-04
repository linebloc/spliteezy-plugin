/* Spliteezy editor panel — an "A/B testing" section in the block editor's
 * document sidebar for pages a test can target.
 * Config is injected via wp_localize_script as window.spliteezyEditorPanel. */
(function (cfg) {
    if (!cfg || !cfg.url || !window.wp || !wp.plugins || !wp.element) return;

    var el     = wp.element.createElement;
    var Button = wp.components.Button;
    var __     = wp.i18n.__;
    // Moved from wp.editPost to wp.editor in WordPress 6.6.
    var Panel =
        (wp.editor   && wp.editor.PluginDocumentSettingPanel) ||
        (wp.editPost && wp.editPost.PluginDocumentSettingPanel);

    if (!Panel) return;

    function SpliteezyEditorPanel() {
        return el(
            Panel,
            { name: 'spliteezy-test', title: __('A/B testing', 'spliteezy') },
            el('p', null, cfg.running
                ? __('An A/B test is running on this page. Edits you save here change the original that visitors are compared against.', 'spliteezy')
                : __('Try a different version of this page on part of your visitors and see which one converts better.', 'spliteezy')
            ),
            el(Button, { variant: cfg.running ? 'secondary' : 'primary', href: cfg.url }, cfg.label)
        );
    }

    wp.plugins.registerPlugin('spliteezy-editor-panel', { render: SpliteezyEditorPanel });
}(window.spliteezyEditorPanel));
