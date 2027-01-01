<?php
declare(strict_types=1);

namespace Bloembraaden;
/**
 * Class Template
 * @package Peat
 * Holds template specific settings and the html of it.
 * Also handles the caching of the html and the prepared template (json).
 */
class Template extends BaseLogic
{
    private array $json_fresh, $partial_templates, $hints, $doublechecking = array(), $json_by_template_id = array();
    private string $html, $version;
    private int $template_id; // instead of row, preventing slow getting of templates
    private bool $for_admin;

    public function __construct(mixed $template, ?int $instance_id = null)
    {
        // @since 0.5.16 you can instantiate the template with null and load it later
        parent::__construct();
        $this->version = Setup::$VERSION;
        $this->type_name = 'template';
        $this->for_admin = true === defined('ADMIN') && true === ADMIN;

        // a full row may be supplied, when that is available from the originating call
        if ($template instanceof \stdClass) {
            $this->row = $template;
            $this->template_id = $template->template_id;
        } elseif (null !== $template) {
            $this->template_id = (int)$template;
            $this->row = db()->fetchTemplateRow((int)$template, $instance_id);
        }
    }

    public function __destruct()
    {
        parent::__destruct();
        unset($this->json_fresh);
        unset($this->partial_templates);
    }

    public function checkIfPublished(): bool
    {
        $json_prepared = db()->appCacheGet("templates/$this->template_id");
        return (json_encode($this->getFreshJson()) === json_encode($json_prepared));
    }

    public function getFreshJson(): array
    {
        if (false === isset($this->json_fresh)) {
            $fresh = $this->prepare($this->cleanTemplateHtml($this->row->html));
            $this->json_fresh = $fresh;
        }

        return $this->json_fresh;
    }

    public function publish(): bool
    {
        // double check existence of folder
        $template_folder = Setup::$DBCACHE . 'templates/';
        if (false === file_exists($template_folder)) {
            $this->addMessage(sprintf(__('Folder %s does not exist.', 'peatcms'), $template_folder), 'error');

            return false;
        }
        // grab the html, prepare into a json object
        $json_prepared = $this->getFreshJson();
        $template_id = $this->template_id;
        // save it to opcache for this template
        if (false === db()->appCacheSet("templates/$template_id", $json_prepared)) {
            $this->addMessage(sprintf(__('Could not write %s to disk.', 'peatcms'), "template $template_id"), 'error');

            return false;
        }
        // save gzipped version for frontend
        //gzencode ( string $data [, int $level = -1 [, int $encoding_mode = FORCE_GZIP ]] ) : string
        // save it to disk: /templates/[template_id].gz
        $template_file = "$template_folder$template_id.gz"; // json saved as gzipped string
        $encoded_json = json_encode($json_prepared);
        if (false === $encoded_json || false === file_put_contents(
                $template_file,
                gzencode($encoded_json, 9), // compress as well
                LOCK_EX
            )
        ) {
            $this->addMessage(sprintf(__('Could not write %s to disk.', 'peatcms'), $template_file), 'error');

            return false;
        }

        return db()->updateColumns('_template', array(
            'published' => true,
            'date_published' => 'NOW()',
        ), $this->getId());
    }

    public function getId(): int
    {
        return $this->template_id;
    }

    public function completeRowForOutput(): void
    {
        if (false === isset($this->row->__instances__)) {
            $this->row->__instances__ = [db()->selectRow('_instance', $this->row->instance_id)];
        }
        Help::prepareAdminRowForOutput($this->row, 'template', (string)$this->getId());
    }

    /**
     * Throws exception if no default template is found
     *
     * @param string $element_name
     * @throws \Exception when loading a default template failed
     * @since 0.5.16
     */
    public function loadDefaultFor(string $element_name): void
    {
        $element_name = strtolower($element_name);
        if (($template_id = db()->getDefaultTemplateIdFor($element_name))) {
            $this->row = db()->fetchTemplateRow($template_id, Setup::$instance_id);
            if (null === $this->row) {
                throw new \Exception("$template_id not found for instance " . Setup::$instance_id);
            }
            $this->template_id = $template_id;
        } elseif (null === $this->loadByTemplatePointer($element_name)) { // try to get it from disk, the peatcms defaults, if that fails you have to throw an error
            throw new \Exception(sprintf('Could not load default template for %s', $element_name));
        }
    }

    /**
     * Tries to load html template from disk and make json on the fly, returns true on success, false on fail
     *
     * @param string $template_name
     * @param bool $admin
     * @return string|null the html or null when not loaded
     * @since 0.5.16
     */
    public function loadByTemplatePointer(string $template_name, bool $admin = false): ?string
    {
        // the name can come from a visitor, it must not be able to point to another folder
        if (1 !== preg_match('/^[a-z0-9_]+$/D', $template_name)) return null;
        if (false === $admin) {
            $location = CORE . "presentation/html_templates/frontend/$template_name.html";
        } else {
            $location = CORE . "presentation/html_templates/admin/$template_name.html";
        }
        if (file_exists($location)) {
            // TODO move the cleaning to the caching procedure
            $html = $this->cleanTemplateHtml(file_get_contents($location));
            $json = $this->prepare($html);
            $this->row = new \stdClass();
            $this->row->html = $html;
            $this->row->json_dirty = $json;
            $this->row->json_prepared = $json;
            $this->row->instance_id = Setup::$instance_id;

            return $html;
        }

        return null;
    }

    /**
     * Tags may already been present from another element, just don’t update then.
     *
     * @param \stdClass $output_object
     * @param \stdClass $tags
     * @return \stdClass
     */
    public function addTags(\stdClass $output_object, \stdClass $tags): \stdClass
    {
        foreach ($tags as $key => $value) {
            if (false === isset($output_object->{$key})) {
                $output_object->{$key} = $value;
            }
        }

        return $output_object;
    }

    /**
     * Add elements when called upon by the template to the output object when found in cache
     *
     * @param \stdClass $output_object
     * @return \stdClass
     */
    public function addComplexTags(\stdClass $output_object): \stdClass
    {
        if (true === isset($output_object->__ref) && ($ref = $output_object->__ref)) {
            if (null !== ($temp = $this->getTemplateForElement($output_object->slugs->{$ref}))) {
                foreach ($temp as $path => $template) {
                    if (true === str_starts_with($path, '__')) continue; // actions cannot be processed here
                    // for now, only get it from cache, if not in cache, then accept the progressive loading
                    if (($object_from_cache = db()->cached($path, 1, true))) {
                        $this->addTags($output_object->slugs, $object_from_cache->slugs);
                        if (true === isset($object_from_cache->__ref) && ($ref = $object_from_cache->__ref)) {
                            $this->addTags($output_object, (object)array($ref => $object_from_cache->slugs->{$ref}));
                        }
                    }
                }
                unset($temp);
            }
        }

        return $output_object;
    }

    /**
     * depends on main ->render() method being called first
     * adds the console + admin html and scripts to the existing html property of this template
     *
     * @param \stdClass $output generated stdClass output from an element or pseudo element
     */
    public function renderConsole(\stdClass $output): void
    {
        if ($html = $this->loadByTemplatePointer('console', true)) {
            // some standard properties
            $output->hints = $this->getHints();
            if (count($output->hints) > 0) {
                $output->hints['title'] = __('Template hints', 'peatcms');
            }
            if (isset($output->__adminerrors__) && count($output->__adminerrors__) > 0) {
                $output->__adminerrors__['title'] = __('Object errors', 'peatcms');
            }
            // render the html
            $html = $this->renderOutput($output, $this->prepare($html));
        }
        // add the html
        $this->insertIntoHtml($this->convertTagsRemaining($html));
        // add admin scripts
        $this->insertIntoHtml("<script id='bloembraaden-admin-js' src='/_front/admin.js?version=$this->version' async='async'></script>", false);
        $this->insertIntoHtml("<link rel='stylesheet' id='bloembraaden-admin-css' href='/_front/admin.css?version=$this->version'>", false);
        // add config for editor
        $default_location = CORE . '../htdocs/_site/editor_config.json';
        $custom_location = CORE . '../htdocs/_site/' . Setup::$PRESENTATION_INSTANCE . '/editor_config.json';
        if (file_exists($default_location)) {
            ob_start();
            echo '<script id="peatcms-editor-config" nonce="';
            echo $output->nonce;
            echo '">';
            echo "\n";
            echo 'const peatcms_editor_config=';
            echo file_get_contents($default_location);
            if (file_exists($custom_location)) {
                echo ';';
                echo "\n";
                echo 'const peatcms_editor_config_custom=';
                echo file_get_contents($custom_location);
            }
            echo ';';
            echo "\n";
            echo '</script>';
            $this->insertIntoHtml(ob_get_clean());
        }
    }

    /**
     * @param array $client_globals
     */
    public function renderGlobalsOnce(array $client_globals): void
    {
        // put global values in a special data element for reading by javascript
        ob_start();
        echo '<div id="peatcms_globals"';
        foreach ($client_globals as $var_name => $value) {
            echo ' data-', $var_name, '=\'';
            echo htmlspecialchars(json_encode($value), ENT_QUOTES);
            //echo str_replace('"', '&quot;', json_encode($value));
            echo '\'';
        }
        echo '></div>';
        $this->insertIntoHtml(ob_get_clean());
    }

    /**
     * Insert html (string) into $this->html at the end of the document (before </body>) or as first element of the
     * head if $end_of_document = false
     *
     * @param string $html_to_insert
     * @param bool $end_of_document @since 0.5.5 added boolean to choose where you want the html (string) inserted
     * @since 0.1.0
     */
    private function insertIntoHtml(string $html_to_insert, bool $end_of_document = true): void
    {
        if ($this->html === '') {
            $this->html = $html_to_insert;
        } else {
            $existing_html = $this->html;
            if (true === $end_of_document) { // put it right before the last </body> tag
                $pos = strrpos($existing_html, '</body>');
            } else { // put it at the beginning, so after the first <head [..] > tag...
                $pos = strpos($existing_html, '<head'); // head may have attributes we need to skip over
                $pos = strpos($existing_html, '>', $pos + 5) + 1; // skip over the > character regarding the position
            }
            if (false === $pos) {
                $this->handleErrorAndStop(
                    'Template does not contain head and / or body tags',
                    sprintf(__('Template must contain at least: %s.', 'peatcms'), htmlentities('<html>, <head>, <body>'))
                );
            }
            $this->html = substr_replace($existing_html, $html_to_insert, $pos, 0);
        }
    }

    /**
     * Simple render function that returns the html
     * Template must be initialized / constructed with the row object for this to work
     * Largely a wrapper for actual renderOutput function
     * @param \stdClass $output
     * @return string
     * @since 0.8.0
     */
    public function renderObject(\stdClass $output): string
    {
        if (false === isset($this->row)) {
            $this->addError('Template must be set / initialized before calling ->renderObject');

            return '';
        }
        if ($this->for_admin) {
            $temp = $this->getFreshJson();
        } else { // get the published value
            $temp = db()->appCacheGet("templates/$this->template_id");
        }
        if (false !== $temp) { // probably false if never published or id's changed in the database
            return $this->convertTagsRemaining($this->renderOutput($output, $temp));
        }
        $this->addError('Template not published or accessible during ->renderObject');

        return '';
    }

    /**
     * Original render function, will render everything using the (element’s) $output object
     * automatically loads the correct template (by id or by file pointer) when not already loaded
     * this must be called as first of all the render functions, we don't check if this is the case
     *
     * @param \stdClass $out
     */
    public function render(\stdClass $out): void
    {
        // @since 0.8.0 use __ref
        if (isset($out->slugs)) {
            $GLOBALS['slugs'] = $out->slugs;
            unset($out->slugs);
        }
        if (isset($out->__ref)) {
            $out = (object)array_merge((array)$GLOBALS['slugs']->{$out->__ref}, (array)$out);
            unset($out->__ref);
        }
        if (null !== ($temp = $this->getTemplateForElement($out))) {
            $this->html = $this->convertTagsRemaining($this->renderOutput($out, $temp));
            unset($temp);

            return;
        }
        if (isset($out->template_pointer) && ($template_pointer = $out->template_pointer)) {
            if (($html = $this->loadByTemplatePointer($template_pointer->name, $template_pointer->admin))) {
                // TODO remember prepared template somewhere?
                $html = $this->renderOutput($out, $this->prepare($html));
                // remove tags remaining once at the end (calls are removed from renderOutput())
                $this->html = $this->convertTagsRemaining($html);
            } else {
                $this->handleErrorAndStop(
                    "Template $template_pointer->name not found in theme ",
                    sprintf(__('Could not get template %s.', 'peatcms'), $template_pointer->name)
                );
            }
        }
        if (false === isset($this->html)) {
            $this->handleErrorAndStop(
                'Template html is not set during render',
                sprintf(__('Could not get template %s.', 'peatcms'), '')
            );
        }
    }

    public static function renderSimply(\stdClass $output, string $template_html): string
    {
        $temp = new Template(null);
        $html = $temp->renderOutput($output, array('__html__' => $template_html)); // ->prepare seams unnecessary
        $temp = null;

        return $html;
    }

    /**
     * @param \stdClass $output
     * @param array $template
     * @return string
     */
    private function renderOutput(\stdClass $output, array $template): string
    {
        $html = $template['__html__'];
        // @since 0.8.0 use __ref
        if (isset($output->__ref)) {
            $output = (object)array_merge((array)$GLOBALS['slugs']->{$output->__ref}, (array)$output);
            unset($output->__ref);
        }
        $check_if = array(); // @since 0.10.7 remember simple tags to check for if-statements in template last
        $pending = array(); // @since 0.32.3 simple tags are replaced together in one pass, see replaceSimpleTags
        foreach ($output as $tag_name => $output_object) { // for each tag in the output object
            if (in_array($out_type = gettype($output_object), array('string', 'integer', 'double', 'boolean'))) {
                if ($out_type === 'boolean') {
                    $output_object = $output_object ? 'true' : 'false'; // else the object will be 1 versus 0...
                } else {
                    $output_object = (string)$output_object;
                }
                $check_if[$tag_name] = $output_object;
                $pending[$tag_name] = $output_object;
            } else {
                $output_object = (array)$output_object; // this is a complex element which might contain indexed values that are rows
                if (isset($template[$tag_name])) {
                    // simple tags before this complex tag are replaced first, as always, the ones after it
                    // will also be replaced in the html this complex tag inserts
                    if (0 !== count($pending)) {
                        $html = $this->replaceSimpleTags($html, $pending);
                        $pending = array();
                    }
                    // for each occurrence in the template, render this $output_object please
                    foreach ($template[$tag_name] as $index => $sub_template) {
                        $sub_template = (array)$sub_template; // TODO TEMP 0.5.5
                        $temp_remember_html = $sub_template['__html__'];
                        if (isset($output_object[0])) { // build rows if present
                            if (isset($output_object['item_count'])) {
                                $count = $output_object['item_count'];
                            } else {
                                $count = count($output_object);
                                $output_object['item_count'] = $count;
                            }
                            //$output_object['__count__'] = $count; //<- count is also added to each row
                            // prepare template for rows
                            $sub_template = $this->prepare_templateForRows($sub_template);
                            if (isset($sub_template['__row__'])) { // only render rows when present in the template
                                // $sub_template contains ['__row__'] indexed array, for all the row parts in ['__html__']
                                // so render those separately..., and finally render the ['__html__']
                                // for each occurrence in the template
                                $sub_template_row = $sub_template['__row__'];
                                foreach ($sub_template_row as $template_index => $row_template) {
                                    ob_start();
                                    foreach ($output_object as $row_index => $row_output) {
                                        if (false === is_int($row_index)) continue; // this is not a row
                                        if (true === is_string($row_output)) { // row consists of a single string value.
                                            $obj = (object)array('value' => $row_output);
                                        } else {
                                            if (isset($row_output->__ref)) {
                                                //$row_output = $GLOBALS['slugs']->{$row_output->__ref};
                                                $row_output = (object)array_merge((array)$GLOBALS['slugs']->{$row_output->__ref}, (array)$row_output);
                                                unset($row_output->__ref);
                                            }
                                            // @since 0.7.6 do not render items that are not online
                                            if (false === $this->for_admin && isset($row_output->online) && false === $row_output->online) continue;
                                            $obj = $row_output;
                                        }
                                        $obj->__index__ = $row_index;
                                        $obj->__count__ = $count;
                                        // if this row doesn't contain any tags that are different for each row,
                                        // just leave it at the first execution, repetition is unnecessary
//                                        if ($row_index === 1) { // check this only the second time the row is processed TODO POC JOERI
//                                            if ($this->renderOutput($obj, (array)$row_template) === $build_rows) {
//                                                // leave it as is and stop processing rows
//                                                $sub_template['__html__'] = $build_rows;//$temp_remember_html;
//                                                break; // don't process any more rows from this $output_object
//                                            }
//                                        }
                                        echo $this->removeComplexTagsRemaining($this->renderOutput($obj, (array)$row_template));
                                    }
                                    $sub_template['__html__'] = str_replace("{{__row__[$template_index]}}", ob_get_clean(), $sub_template['__html__']);
                                }
                            }
                        }
                        // propagate session to sub-object (todo more standard properties?)
                        if ('__session__' !== $tag_name && true === isset($output->__session__)) $output_object['__session__'] = $output->__session__;
                        $sub_html = $this->renderOutput((object)$output_object, $sub_template);
//                        // temp debug
//                        if ('__pages__' === $tag_name) {
//                            $sub_html = $this->renderOutput((object)$output_object, $sub_template, true);
//                            var_dump($sub_template,$sub_html, $temp_remember_html);
//                            die(' RI@$P%O$I#');
//                        }
                        // remove entirely if no content was added, or when the list is empty and the template has no __row__:
                        // then the template itself is the row, and would show one empty item
                        if ($sub_html === $temp_remember_html
                            || (0 === ($output_object['item_count'] ?? null) && false === isset($sub_template['__row__']) && false === isset($output_object['slug']))
                        ) {
                            $sub_html = '';
                        } else {
                            $sub_html = $this->removeComplexTagsRemaining($sub_html);
                        }
                        $html = str_replace("{{{$tag_name}[$index]}}", $sub_html, $html);
                    }
                }
            }
        }
        if (0 !== count($pending)) $html = $this->replaceSimpleTags($html, $pending);
        //$check_if = array_reverse($check_if, true); // check in reverse order, to target the ::value:: in deeper nested tags first
        foreach ($check_if as $tag_name => $output_object) {
            // @since 0.4.12: simple elements can show / hide parts of the template
            while (false !== ($str_pos = strpos($html, "{{{$tag_name}:"))) {
                $tag_start = $str_pos;
                $content = false;
                // @since 0.7.9 you can use ‘equal to’ operator ‘==’
                if (strpos($html, "{{{$tag_name}:==") === $str_pos) {
                    $str_pos = $str_pos + strlen($tag_name) + 5;
                    $equals_end = strpos($html, ':', $str_pos);
                    // the value to compare must be plain, when the closing colon is missing it would swallow template html
                    if (false !== $equals_end
                        && 0 === preg_match('/[{}<>]/', ($equals = substr($html, $str_pos, $equals_end - $str_pos)))
                    ) {
                        $is_false = (false === isset($output->{$tag_name}) || strtolower((string)$output->{$tag_name}) !== strtolower($equals));
                        $content_start = $equals_end + 1;
                        $content = $this->getIfsContent($html, $content_start);
                    }
                } else {
                    $is_false = (!$output_object || 'false' === $output_object);
                    $content_start = $str_pos + strlen($tag_name) + 3;
                    $content = $this->getIfsContent($html, $content_start);
                }
                if (false === $content) {
                    $html = str_replace(
                        "{{{$tag_name}:",
                        "If-error for $tag_name",
                        $html
                    );
//                        echo '<textarea style="width:75vw;height:145px">';
//                        var_dump($tag_name, $output_object, $content);
//                        echo '</textarea>';
                    continue;
                }
                $parts = $this->splitNot($content); // the content can be divided in true and false part using :not:
                // take the exact original string, so the replacement always succeeds and the loop progresses
                $str_to_replace = substr($html, $tag_start, $content_start + strlen($content) + 2 - $tag_start);
                if ($is_false) {
                    if (count($parts) > 1) { // display the 'false' part
                        $html = str_replace($str_to_replace, $parts[1], $html);
                    } else { // forget it
                        $html = str_replace($str_to_replace, '', $html);
                    }
                } else { // display the 'true' part
                    $true_part = $parts[0];
                    if (true === str_contains($true_part, '::value::')) {
                        // subsitute the ::value:: with the actual value for this level only, not the nested levels
                        $parts = explode('::value::', $true_part);
                        $bracket_count = 0;
                        $parts_length = count($parts);
//                        echo '<textarea style="width:75vw;height:70px">';
//                        var_dump($tag_name, $parts_length, $parts);
//                        echo '</textarea>';
                        foreach ($parts as $index => $part) {
                            if ($index === $parts_length - 1) break;
                            $bracket_count += substr_count($part, '{{') - substr_count($part, '}}');
//                            echo '<textarea style="width:75vw;height:70px">';
//                            var_dump($bracket_count, $output_object, $part);
//                            echo '</textarea>';
                            if (0 === $bracket_count) {
                                $parts[$index] = $part . self::inert($output_object);
                            } else {
                                $parts[$index] = "$part::value::";
                            }
                        }
                        $true_part = implode($parts);
//                        echo '<textarea style="width:75vw;height:70px">';
//                        var_dump($true_part);
//                        echo '</textarea>';
                    }
                    $html = str_replace($str_to_replace, $true_part, $html);
                }
//                echo '<textarea style="width:75vw;height:145px">';
//                var_dump($tag_name, $output_object, $str_to_replace, $parts);
//                echo '</textarea>';
            }
        }
        $check_if = null;
        $output = null;
        $output_object = null;

        // @since 0.21.0 process not parts for absent tags:
        while (false !== ($start = strpos($html, ':not:'))) {
            $content = $this->getIfsContent($html, $start + 5);
            if (false === $content) {
                $html = substr_replace($html, ' <span class="error">NOT ERROR</span> ', $start, 5);
            } else {
                $html = str_replace(":not:$content}}", "}}$content", $html);
            }
        }

        return $html;
    }

    private function splitNot(string $html): array
    {
        //return explode(':not:', $html);
        // split the content by :not:, but only on this level of {{ }}, not a deeper level!
        $parts = explode(':not:', $html);
        $assembler = '';
        foreach ($parts as $index => $part) {
            $assembler .= $part;
            // outer {{ (and tag) are removed
            // so the correct level is the one with no extra {{ or }} around the :not:, that would be 1 level deeper
            if (substr_count($assembler, '{{') === substr_count($assembler, '}}')) {
                $assembler .= ':the_real_not:';
            } else {
                $assembler .= ':not:'; // restore original :not: for later
            }
        }
        return explode(':the_real_not:', $assembler);
    }

    /**
     * @param string $html
     * @param int $str_pos
     * @return false|string returns false if there is a (nested) if error, string content otherwise
     */
    private function getIfsContent(string $html, int $str_pos): false|string
    {
        $end_pos = strpos($html, '}}', $str_pos);
        if (false === $end_pos) { // error: if tag has no end
            return false;
        }
        $content = substr($html, $str_pos, $end_pos - $str_pos);
        // @since 0.16.3 allow nested ifs
        if (true === str_contains($content, '{{')) {
            while (substr_count($content, '{{') > substr_count($content, '}}')) {
                //while (count(explode('{{', $content)) > count(explode('}}', $content))) {
                $end_pos = strpos($html, '}}', $end_pos + 2);
                if (false === $end_pos) { // error: if tag has no end
                    return false;
                }
                $content = substr($html, $str_pos, $end_pos - $str_pos);
            }
        }

        return $content;
    }

    /**
     * @param string $html The html you want to check for complex tags
     * @return string|null The first complex tag name found in $html or null when no complex tag exists
     */
    private function findComplexTagName(string $html): ?string
    {
        $start = strpos($html, '{%');
        if ($start !== false) {
            // grab the tagName:
            $start += 2;

            return substr($html, $start, strpos($html, '%}', $start) - $start);
        }

        return null;
    }

    /**
     * @param string $tag_name
     * @param string $html
     * @param int $offset
     * @return string|null the whole tagstring, or null on failure
     */
    private function getComplexTagString(string $tag_name, string $html, int $offset = 0): ?string
    {
        // always grab them with an EVEN number of complex tags between them
        $search = "{%$tag_name%}";
        $start = strpos($html, $search);
        if ($offset <= $start) $offset = $start + 1;
        if ($offset < strlen($html)) {
            $end = strpos($html, $search, $offset); // look for the next occurrence of this complex tag
            if ($end !== false) {
                $end += strlen($search);
                $string = substr($html, $start, $end - $start); // this string includes the outer complex tags
                if ($this->hasCorrectlyNestedComplexTags($string)) {
                    $this->doublechecking = array();

                    return $string;
                } else {
                    if (true === isset($this->doublechecking[$string])) {
                        $this->addError("Error in ->getComplexTagString for this string: $string");
                        $this->addMessage(sprintf(__('Error in template for %s.', 'peatcms'), htmlentities($string)), 'error');

                        return str_replace($search, '', $string); // this is clearly broken, it will display something ugly anyway
                    } else {
                        $this->doublechecking[$string] = true;
                    }
                    // these are nested tags, so skip the next same one as well, to speed things up
                    $offset = strpos($html, $search, $end + 1) + 1;

                    return $this->getComplexTagString($tag_name, $html, $offset);
                }
            }
        }

        return null;
    }

    /**
     * @param string $string the string to check for (nested) complex tags
     * @return bool true when the tags are correctly nested, false when not
     */
    private function hasCorrectlyNestedComplexTags(string $string): bool // used to be hasEvenNumberOfComplexTags
    {
        $matches = array();
        if (false === preg_match_all('/(\{\%[a-zA-Z0-9_\-]+\%\})/', $string, $matches, 1)) {
            return false;
        }
        $tags = $matches[0]; // see docs for preg_match_all
        $open = array();
        // check the piramidity of the tags, they must be correctly nested,
        foreach ($tags as $tag) {
            if ($tag === end($open)) {
                array_pop($open);
            } else {
                $open[] = $tag;
            }
        }
        return 0 === count($open);
    }

    /**
     * @return array
     */
    private function getPartialTemplates(): array
    {
        if (false === isset($this->partial_templates)) {
            // get partial templates that belong to the same instance as this template does
            $rows = db()->getPartialTemplates($this->row->instance_id);
            $partials = array(); // named array holding template rows, by template_name
            foreach ($rows as $key => $row) {
                if (isset($partials[$partial_name = strtolower($row->name)])) {
                    $this->addMessage(sprintf(__('Multiple templates found with name %s.', 'peatcms'), $partial_name), 'warn');
                }
                $partials[$partial_name] = $row;
            }
            unset($rows);
            $this->partial_templates = $partials;
            unset($partials);
        }

        return $this->partial_templates;
    }

    public function getPrepared(string $html): array
    {
        return $this->prepare($this->cleanTemplateHtml($html));
    }

    private function prepare(string $html): array
    {
        // replace all the include tags with the partial templates
        while (false !== ($pos = strpos($html, '{{>'))) {
            $pos += 3;
            $end = strpos($html, '}}', $pos);
            $partial_name_lower = strtolower(($partial_name = substr($html, $pos, $end - $pos)));
            $partials = $this->getPartialTemplates();
            if (isset($partials[$partial_name_lower])) {
                $temp = new Template($partials[$partial_name_lower]);
                $html = str_replace("{{>$partial_name}}", $this->cleanTemplateHtml($temp->row->html), $html); // insert the partial into this html
            } else {
                $this->addMessage(sprintf(__('Template %1$s not found for inclusion in %2$s.', 'peatcms'), $partial_name, $this->row->name), 'warn');
                $html = str_replace("{{>$partial_name}}", '', $html); // remove the partial tag
            }
        }
        $template = array();
        // find all the first level complex tags and save them in array as a separate template to be reinserted later
        while (($tag_name = $this->findComplexTagName($html))) {
            if (false === isset($template[$tag_name])) $template[$tag_name] = array();
            if (($string = $this->getComplexTagString($tag_name, $html))) {
                $number = count($template[$tag_name]);
                $template[$tag_name][$number] = $this->prepare($this->getInnerContent($string));
                // @since 0.23.0 replace only once, for the same exact command can occur multiple times
                $pos = strpos($html, $string);
                $html = substr($html, 0, $pos) . "{{{$tag_name}[$number]}}" . substr($html, $pos + strlen($string));
                //$html = str_replace($string, "{{{$tag_name}[$number]}}", $html);
            } else {
                $this->addMessage(
                    sprintf(__('Error in complex tag string %s.', 'peatcms'), $tag_name),
                    'warn');
                $html = str_replace("{%$tag_name", '', $html);
            }
        }
        // add the correct javascript and css location(s) this template needs
        // instance has a global date_published for now we should adhere to regarding the js and css versioning
        if (true === str_contains($html, '</head>')) {
            // build css and js link for the head
            ob_start();
            if (false === isset($this->row->element) || 'invoice' !== $this->row->element) {
                $instance_id = $this->getInstanceId();// ?? Setup::$instance_id;
                $file_location = Setup::$DBCACHE . "css/$instance_id.css";
                $css_ok = false;
                if (false === Setup::$VERBOSE && true === file_exists($file_location)) {
                    echo '<style id="bloembraaden-css">';
                    echo file_get_contents($file_location);
                    echo '</style>';
                    if (ob_get_length() < 500) {
                        ob_clean();
                        unlink($file_location);
                        $this->addError(sprintf('%s was empty, removed.', $file_location));
                    } else {
                        $css_ok = true;
                    }
                }
                if (false === $css_ok) { // link to server generated stylesheet
                    echo '<link rel="stylesheet" id="bloembraaden-css" href="/__action__/stylesheet?version=';
                    echo $this->version;
                    echo '-{{template_published}}">';
                }
            }
            echo '<script id="bloembraaden-js" src="/__action__/javascript?version=';
            echo $this->version;
            echo '-{{template_published}}" async="async" defer="defer"></script>';
            echo '</head>';
            // replace the end of the head tag with these scripts / links
            $html = str_replace('</head>', ob_get_clean(), $html);
        }
        $template['__html__'] = $html;

        return $template;
    }

    private function cleanTemplateHtml(?string $html): string
    {
        if (null === $html) return '';
        $html = str_replace(array("\r", "\n", "\t"), '', $html);
        while (true === str_contains($html, '  ')) {
            $html = str_replace('  ', ' ', $html);
        }
        //$html = str_replace('> <', '><', $html);
        $html = str_replace('{{> ', '{{>', $html);
        $html = str_replace('{{ ', '{{', $html);
        $html = str_replace(' }}', '}}', $html);
        $html = str_replace('{% ', '{%', $html);
        $html = str_replace(' %}', '%}', $html);

        return $html;
    }

    private function prepare_templateForRows(array $template): array
    {
        $html = $template['__html__'];
        // convert the whole line to a row, this will be undone during processing
        // when it turns out this template does not contain tags specific for the row
        if (false === isset($template['__row__'])) {
            $template['__row__'] = array($template);
            $html = '{{__row__[0]}}';
        }
        $template['__html__'] = $html;

        return $template;
    }

    /**
     * Searches a string for remaining tags
     * complex tags {%...%} are converted to indexed option element
     * simple tags {{...}} are removed at the end
     *
     * @param string $html the html to strip remaining tags from
     * @return string Always returns $html with the tags stripped or unchanged when the tags were not found
     */
    private function convertTagsRemaining(string $html): string
    {
        // all the tags with indexes may be progressive loading tags, they must be replaced with an option tag
        for ($index = 0; $index < 100; ++$index) {
            $search = "[$index]}}";
            if (false === str_contains($html, $search)) break; // don't loop any further if the indexes became too high
            // grab all the tags to replace
            $arr = explode($search, $html);
            foreach ($arr as $key => $html_part) {
                $tag_name = substr($html_part, strrpos($html_part, '{{') + 2);
                $replacer = "{{{$tag_name}$search";
                $html = str_replace($replacer, "<option data-peatcms-placeholder='1' id='{$tag_name}_$index'></option>", $html);
            }
        }
        // now only single tags should be left, remove them
        while ($start = strpos($html, '{{')) {
            $end = strpos($html, '}}', $start);
            $next_start = strpos($html, '{{', $start + 2);
            while (false !== $next_start && $next_start < $end) {
                $next_start = strpos($html, '{{', $end);
                $end = strpos($html, '}}', $end + 2);
            }
            if (false === $end) {
                $search = mb_strcut($html, $start, 20);
                $this->addHint("tag error: $search...");
                $html = str_replace($search, '<span class="error">tag_error</span>', $html);
            }
            $search = substr($html, $start, $end - $start + 2);
            $html = str_replace($search, '', $html);
        }

        return $html;
    }

    /**
     * Replaces all simple tags {{tag}} and {{tag|function_name(arg)|other}} in one pass
     *
     * @param string $html
     * @param array $values tag_name => string value
     * @return string
     * @since 0.32.3
     */
    private function replaceSimpleTags(string $html, array $values): string
    {
        if (false === str_contains($html, '{{')) return $html;

        return preg_replace_callback('/\{\{([^{}|]+?)(\|[^{}]*)?}}/', function (array $matches) use ($values): string {
            // other tags and if-statements, e.g. {{tag:...}}, remain untouched
            if (false === isset($values[$tag_name = $matches[1]])) return $matches[0];
            // @since 0.4.6: simple tags can be processed using a function, {{tag|function_name}}
            if (isset($matches[2]) && '' !== $matches[2]) {
                return self::inert($this->applyFunctions($values[$tag_name], substr($matches[2], 1)));
            }

            return self::inert($values[$tag_name]);
        }, $html) ?? $html;
    }

    /**
     * Values must never be able to contain live template syntax, e.g. content with {{nonce}} would get the real nonce
     * Applied after the template functions, so e.g. |encode_for_template is not encoded twice
     *
     * @param string $value
     * @return string the value with { } and :not: html encoded, so no processing will take place
     * @since 0.32.3
     */
    private static function inert(string $value): string
    {
        if (false === str_contains($value, '{') && false === str_contains($value, '}') && false === str_contains($value, ':not:')) {
            return $value;
        }

        return str_replace(array('{', '}', ':not:'), array('&#123;', '&#125;', '&#58;not&#58;'), $value);
    }

    /**
     * @param string $value
     * @param string $chain the template functions separated by pipes, e.g. clean|str_limit(20)
     * @return string the value after applying the functions in order
     * @since 0.32.3: functions can be chained and accept an argument
     */
    private function applyFunctions(string $value, string $chain): string
    {
        foreach (explode('|', $chain) as $call) {
            if (1 === preg_match('/^([a-z0-9_]+)(?:\((.*)\))?$/i', trim($call), $matches)
                && method_exists($this, $method_name = "peat_$matches[1]")
            ) {
                $value = (string)$this->{$method_name}($value, $matches[2] ?? null);
            } else {
                // @since 0.5.9: when not found add a hint but stay silent in the contents (for javascript-only functions)
                $this->addHint(strip_tags($call) . ' not found');
            }
        }

        return $value;
    }

    private function removeComplexTagsRemaining(string $html): string
    {
        for ($index = 0; $index < 100; ++$index) {
            $search = "[$index]}}";
            if (false === str_contains($html, $search)) break; // don't loop any further if the indexes became too high
            // grab all the tags to replace
            $arr = explode($search, $html);
            foreach ($arr as $key => $html_part) {
                $tag_name = substr($html_part, strrpos($html_part, '{{') + 2);
                $replacer = "{{{$tag_name}$search";
                $html = str_replace($replacer, '', $html);
            }
        }
        return $html;
    }

    public function addHint(string $message)
    {
        $this->hints[] = $message;
    }

    public function getHints(): array
    {
        return $this->hints ?? array();
    }

    private function getInnerContent(string $string): string // this assumes the string is correct, there are no checks
    {
        $start = strpos($string, '%}') + 2; // start at the end of the opening tag
        $end = strrpos($string, '{%'); // end at the beginning of the closing tag (notice strrpos: REVERSE here)

        return substr($string, $start, $end - $start);
    }

    public function getCleanedHtml(): string
    {
        $parts = explode('</script>', $this->html);
        $i = 0;
        // @since 0.10.4 remove options from script blocks, e.g. ld+json that is rendered in the template
        foreach ($parts as $index => $part) {
            while (false !== ($option_pos = strrpos($part, '<option'))
                && false !== ($script_pos = strrpos($part, '<script'))
                && $option_pos > $script_pos
            ) {
                $option_end = strpos($part, '</option>', $option_pos);
                $option_str = substr($part, $option_pos, $option_end + 9 - $option_pos);
                $part = str_replace($option_str, '', $part);
                if (15 === ++$i) break;
            }
            $parts[$index] = $part;
        }

        return implode('</script>', $parts);
    }

    /**
     * Returns the template object based on the template id present in the output object (element)
     * Caches the object by template_id for the request
     *
     * @param \stdClass $out
     * @return array|null
     */
    private function getTemplateForElement(\stdClass $out): ?array
    {
        if ('template' !== ($type_name = $out->type_name)
            && true === isset($out->template_id)
            && 0 < ($template_id = $out->template_id)
        ) {
            if (true === isset($this->json_by_template_id[$template_id])) {
                return $this->json_by_template_id[$template_id];
            }
            $json_prepared = db()->appCacheGet("templates/$template_id");
            // non-admins only need the json, or bust
            if (false === $this->for_admin) {
                if (false === $json_prepared) {
                    $this->addError(sprintf("Template $template_id not published in %s", Setup::$INSTANCE_DOMAIN));
                    return null;
                }
                $this->json_by_template_id[$template_id] = $json_prepared;
                return $json_prepared;
            }

            // admins need to get fresh json, and fill the row for other methods
            $json_admin = null;
            if (true === isset($this->row)
                || ($this->row = db()->fetchTemplateRow($template_id, Setup::$instance_id))
            ) {
                if (null === $json_prepared) {
                    $this->row->json_prepared = null;
                } else {
                    $this->row->json_prepared = $json_prepared;
                }
                $json_admin = $this->getFreshJson();
            } elseif (true === isset($out->id)
                && ($template_id = db()->getDefaultTemplateIdFor($type_name))
            ) {
                // this can only happen when templates are deleted willy nilly...
                if (($this->row = db()->fetchTemplateRow($template_id, Setup::$instance_id))) {
                    $json_admin = $this->getFreshJson();
                    db()->updateElement(new Type($type_name), array('template_id' => $template_id), $out->id);
                    $this->addError("Template id updated to $template_id for $out->title_parsed ($type_name)");
                }
            }
            $this->json_by_template_id[$template_id] = $json_admin; // can be null if never published or id's changed in the database

            return $json_admin;
        }

        return null;
    }

    /**
     * SECTION with functions (filters) that can be called in the template within a simple tag
     * using a pipe character | (eg: {{title|clean}}
     * Ideally these should exactly mirror the ones in javascript (peat.js)...
     */
    /**
     * @param string $str the dirty (html) string
     * @return string stripped and cleaned version for use in head, textareas etc.
     * @noinspection PhpUnusedPrivateMethodInspection This is a template function callable from templates using |clean
     */
    private function peat_clean(string $str, ?string $arg = null): string
    {
        $str = str_replace(array("\n", "\r", "\t"), ' ', strip_tags(str_replace('><', '> <', $str)));
        // @since 0.32.3 the value is html already, normalize it without escaping existing entities again (&amp;amp;)
        return Help::escape(Help::unescape($str));
    }

    /**
     * @param string $str the (html) string that may contain template tags
     * @return string all the curly brackets and :not: statements are html encoded so no processing will take place
     */
    private function peat_no_render(string $str, ?string $arg = null): string
    {
        return self::inert($str);
    }

    private function peat_as_float(string $str, ?string $arg = null): float
    {
        return Help::asFloat($str, 0);
    }

    private function peat_minus_one(string $str, ?string $arg = null): string
    {
        if (is_numeric($str)) return (string)((int)$str - 1);

        return $str;
    }

    private function peat_plus_one(string $str, ?string $arg = null): string
    {
        if (is_numeric($str)) return (string)((int)$str + 1);

        return $str;
    }

    private function peat_encode_for_template(string $str, ?string $arg = null): string
    {
        $str = htmlentities($str);

        return $this->peat_no_render($str);
    }

    private function peat_enquote(string $str, ?string $arg = null): string
    {
        return str_replace('"', '&quot;', $str);
    }

    private function peat_to_upper(string $str, ?string $arg = null): string
    {
        return mb_strtoupper($str);
    }

    private function peat_to_lower(string $str, ?string $arg = null): string
    {
        return mb_strtolower($str);
    }

    private function peat_uc_first(string $str, ?string $arg = null): string
    {
        return ucfirst($str);
    }

    /**
     * {{tag|str_limit(20)}} limits the string to 20 characters, ending in … when it was cut
     * @since 0.32.3
     */
    private function peat_str_limit(string $str, ?string $arg = null): string
    {
        $limit = (int)$arg;
        if ($limit < 1 || mb_strlen($str) <= $limit) return $str;
        $str = rtrim(mb_substr($str, 0, $limit - 1));
        // don’t leave half an html entity (e.g. &amp;) at the end
        $str = rtrim(preg_replace('/&[#a-z0-9]*$/i', '', $str));

        return "{$str}…";
    }
}
