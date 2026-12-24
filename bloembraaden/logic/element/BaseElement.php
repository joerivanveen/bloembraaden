<?php
declare(strict_types=1);

namespace Bloembraaden;
class BaseElement extends BaseLogic implements Element
{
    /** Columns that refer to a parent element, in order of the chain */
    public const PARENT_COLUMNS = array('product_id', 'serie_id', 'brand_id');
    // $row, $template_pointer, $type_name, defined in BaseLogic
    protected array $properties;
    protected \stdClass $linked_types;
    private bool $include_hidden = false, $visible_only = false; // the second one is about the linked items in the row now

    public function __construct(?\stdClass $row = null)
    {
        parent::__construct($row);
    }

    public function fetchById(int $id = 0): ?BaseElement
    {
        if ($id > 0) {
            if (true === isset($this->row)) {
                $type_name = $this->getType()->typeName();
                $this->addError("fetchById() called on an already filled $type_name with id: $id");
            }
            if (($this->row = db()->fetchElementRow($this->getType(), $id))) {
                return $this;
            }
        }

        return null;
    }

    private function refreshRow(): bool
    {
        if (($row = db()->fetchElementRow($this->getType(), $this->getId()))) {
            // update the row with fresh values (leave everything else alone)
            foreach ($row as $column_name => $value) {
                $this->row->{$column_name} = $value;
            }
            $row = null;

            return true;
        }

        return false;
    }

    public function create(?bool $online = false): ?int
    {
        $this->addError('element->create() needs to be overridden by the child class');

        return null;
    }

    public function update(array $data): bool
    {
        $peat_type = $this->getType();
        foreach ($data as $column_name => $column_value) {
            if (false === in_array($column_name, self::PARENT_COLUMNS, true)) continue;
            // ids must be int, a numeric string would be saved by Table without being checked here
            if (false === is_int($column_value) || null === ($arr = $this->updateRef($column_name, $column_value))) {
                $this->addError(sprintf('Refused %1$s %2$s, not an id in this instance', $column_name, var_export($column_value, true)));

                return false;
            }
            $data = array_merge($data, $arr);
        }
        if (true === db()->updateElement($peat_type, $data, $this->getId())) {
            // get a fresh row straight from the database, if that fails, the element is deleted, or otherwise gone
            $this->row->deleted = (false === $this->refreshRow());
            // update ci_ai
            if (false === db()->updateSearchIndex($this)) {
                $this->addError("Could not update search index column for {$this->getSlug()}");
            }

            return true;
        }

        return false;
    }

    /**
     * @return bool success
     * @since 0.5.7
     */
    public function delete(): bool
    {
        return $this->update(array('deleted' => true));
    }

    /**
     * For product_id also update the serie_id, for serie_id also update the brand_id
     *
     * @param string $column_name one of self::PARENT_COLUMNS
     * @param int $column_value id of the parent, 0 for no parent
     * @return array|null the columns to update, or null when the parent is not found in the current instance
     */
    public function updateRef(string $column_name, int $column_value): ?array
    {
        $arr = array($column_name => $column_value);
        if (0 === $column_value) return $arr; // no parent
        // fetchElementRow only returns elements of the current instance
        $type = new Type(substr($column_name, 0, -3)); // remove _id to get type name
        if (null === ($parent = db()->fetchElementRow($type, $column_value))) return null;
        if ('product_id' === $column_name) {
            if (0 === ($serie_id = $parent->serie_id)) {
                $this->addMessage(sprintf(__('%1$s not set for this %2$s.', 'peatcms'), 'Series', 'product'), 'warn');

                return $arr;
            }
            if (null === ($parent = db()->fetchElementRow(new Type('serie'), $serie_id))) {
                $this->addError(sprintf('Parent chain update fail for serie_id %s', $serie_id));

                return $arr;
            }
            $arr['serie_id'] = $serie_id;
        }
        if ('brand_id' !== $column_name) { // $parent is the serie here
            if (0 === ($brand_id = $parent->brand_id)) {
                $this->addMessage(sprintf(__('%1$s not set for this %2$s.', 'peatcms'), 'Brand', 'series'), 'warn');
            } else {
                $arr['brand_id'] = $brand_id;
            }
        }

        return $arr;
    }

    /**
     * Pages only contain linked items visitors can see, call this to have getOutput() include the others, for the edit screen
     */
    public function includeHidden(): void
    {
        $this->include_hidden = true;
    }

    /**
     * Always returns all the linked items, including the ones visitors cannot see
     *
     * @param string|null $element_name
     * @return array two-dimensional named array containing the plural tags (indexed array) by plural tag (e.g. __products__)
     */
    public function getLinked(?string $element_name = null): array
    {
        $linked = $this->getLinkedTypes();
        $arr = array();
        foreach ($linked as $type => $relation) {
            $plural_tag = "__{$type}s__";
            if (isset($this->row->{$plural_tag})) {
                $arr[$type] = $this->row->{$plural_tag};
            } else {
                $arr[$type] = [];
            }
        }
        if (null === $element_name) return $arr;
        if (isset($arr[$element_name])) return $arr[$element_name];

        return array();
    }

    public function getLinkedTypes(bool $visible_only = false): \stdClass
    {
        if ($visible_only !== $this->visible_only) { // what is in the row now cannot be used
            foreach ($this->linked_types ?? array() as $type => $relation) {
                unset($this->row->{"__{$type}s__"});
            }
            unset($this->linked_types);
            $this->visible_only = $visible_only;
        }
        if (false === isset($this->linked_types)) {
            $this->fetchLinked();
        }

        return $this->linked_types;
    }

    /**
     * @param int $variant_page the page of variants to go to
     * @return int the number of variants in the new page (0 when no variants are in the page)
     */
    public function pageVariants(int $variant_page): int
    {
        // search must override this
        if (isset($this->row->__variants__)) {
            // remove all current variants from $globals['slugs']
            foreach ($this->row->__variants__ as $index => $obj) {
                if (false === is_int($index)) continue;
                unset($GLOBALS['slugs']->{$obj->__ref});
            }
            // clean the linked table
            unset($this->row->__variants__);
            // call fetchlinked again, will overwrite any linked items that aren’t set (yet)
            if (true === $this->fetchLinked()) {
                // return the number of variants
                return $this->row->__variants__['item_count'] ?? 0;
            } else {
                $this->addError('pageVariants failed...');
            }
        }

        return 0; // stop it!
    }

    /**
     * @return bool true when success, false on failure
     * @since 0.0.0
     * @since 0.8.3 it checks whether values are already set, so you can call it multiple times to update e.g. __variants__ only
     */
    protected function fetchLinked(): bool // pay attention, use ->getLinkedTypes() to get linked elements, never use ->fetchLinked directly
    {
        // fetch linked elements for this and add them to $this->row
        if ('search' === $this->type_name) { // search doesn’t have linked elements nor an id, so just leave it at that
            $this->linked_types = new \stdClass();

            return true;
        }
        $id = $this->getId();
        $peat_type = $this->getType();
        if (!$id) {
            $this->addError(__CLASS__ . "->fetchLinked() called while id is $id");
            $this->linked_types = new \stdClass();

            return false;
        }
        $linked_types = db()->getLinkTables($peat_type);
        foreach ($linked_types as $linked_type_name => $relation) {
            if ('x_value' === $linked_type_name) { // linked property values are a special breed...
                if ('properties' === $relation) {
                    if (false === isset($this->row->__x_values__)) {
                        // to improve performance we only get property slug and title, and property_value slug and title
                        $this->row->__x_values__ = db()->fetchPropertyRowsLinked($peat_type, $id) ?? array();
                        $this->row->__x_values__['item_count'] = count($this->row->__x_values__);
                    }
                } elseif (1 === $this->nested_level) { // only get these from base property and property_value
                    // relation must be the other way around, an indexed array is supplied containing the elements linked
                    //if (false === is_array($relation)) $this->handleErrorAndStop('x_value relation must contain array');
                    foreach ($relation as $index => $element_name) {
                        $linked_type = new Type($element_name);
                        $plural_tag = "__{$element_name}s__";
                        if (false === isset($this->row->{$plural_tag})) {
                            $this->row->{$plural_tag} = array('item_count' => 0); // 0 items until filled, so the template can check for it
                            if (($tmp = db()->fetchElementRowsLinkedX(
                                $peat_type, $id, $linked_type, $this->variant_page_size, $this->variant_page_counter, $this->getProperties()
                            ))) {
                                foreach ($tmp as $key => $row) {
                                    if (false === self::rowCanBeSeen($row)) continue; // the edit screen does not show these
                                    $this->row->{$plural_tag}[] = $linked_type->getElement($row)->getOutput(1);
                                    ++$this->row->{$plural_tag}['item_count'];
                                }
                            }
                        }
                    }
                }
            } else {
                $linked_type = new Type($linked_type_name);
                // property values are only shown one deep, and always shown all, so decouple $nested_level
                $nested_level = ('property_value' === $linked_type_name) ? 2 : $this->nested_level;
                $plural_tag = "__{$linked_type_name}s__"; // this is for the template etc., '__files__' in stead of 'file'
                if (false === isset($this->row->{$plural_tag})) {
                    $this->row->{$plural_tag} = array('item_count' => 0); // 0 items until filled, so the template can check for it
                    if (($tmp = db()->fetchElementRowsLinked(
                        $peat_type, $id, $linked_type, $relation, $this->variant_page_size, $this->variant_page_counter, $this->visible_only
                    ))) {
                        $this->linked_positions[$linked_type_name] = array();
                        foreach ($tmp as $key => $row) {
                            if (true === $this->visible_only && false === self::rowCanBeSeen($row)) {
                                $this->linked_positions[$linked_type_name][] = null;
                                continue;
                            }
                            // linked items only one level deep, or else you create loops with elements
                            // linking up and down cross relationships
                            $linked = $linked_type->getElement($row)->getOutput($nested_level);
                            $this->linked_positions[$linked_type_name][] = $linked;
                            $this->row->{$plural_tag}[] = $linked;
                            ++$this->row->{$plural_tag}['item_count'];
                            // in the deepest level, only display the first record (e.g. first image) when requested
                            // NOTE use $this->nested_level to check for the loop or the one, not $nested_level
                            if ($this->nested_level > 1 && true === $this->nested_show_first_only) break;
                        }
                    }
                }
            }
        }
        $this->linked_types = $linked_types; // this is also available in the table_info as linked_tables, but only for admins

        return true;
    }

    public function link(string $sub_element_name, int $sub_id, bool $unlink = false): bool
    {
        unset($this->linked_types); // these are possibly changed
        if (($sub_type = new Type($sub_element_name))) {
            if (db()->upsertLinked($this->getType(), $this->getId(), $sub_type, $sub_id, $unlink)) {
                // todo special case for the element unlinked is really not nice
                if (true === $unlink) {
                    $element = $sub_type->getElement()->fetchById($sub_id);

                    return $element->reCache();
                }

                return $this->reCache();
            }
        } else {
            $this->addError("Could not link $sub_element_name");
        }

        return false;
    }

    public function linkX(int $property_id, int $property_value_id): bool
    {
        if (db()->addXValueLink($this->getType(), $this->getId(), $property_id, $property_value_id)) {
            return $this->reCache();
        } else {
            $this->addError('Could not link property');
        }

        return false;
    }

    public function orderLinked(string $linkable_type_name, string $slug, string $before_slug, bool $full_feedback = true): array
    {
        if ($slug === $before_slug) {
            return $this->refreshLinked($linkable_type_name, $full_feedback);
        }

        $linkable_type = new Type($linkable_type_name);
        $elements = $this->getLinked()[$linkable_type_name];
        $order_column = ($this->getLinkedTypes()->{$linkable_type_name} === 'cross_parent') ? 'o' : 'sub_o';
        $keep_order = 1;
        $is_ordered = false;
        foreach ($elements as $key => $element_row) {
            if (false === is_int($key)) continue;
            if (false === isset($element_row->slug)) $element_row = $GLOBALS['slugs']->{$element_row->__ref};
            $link_element = $linkable_type->getElement($element_row);
            if ($link_element->getSlug() === $slug) continue; // don't process the dropped item in the row
            if ($link_element->getSlug() === $before_slug) {
                $dropped_element = db()->fetchElementIdAndTypeBySlug($slug);
                db()->upsertLinked($this->getType(), $this->getId(),
                    new Type($dropped_element->type_name), $dropped_element->id, false, $keep_order);
                $keep_order++;
                $is_ordered = true;
            }
            if ($link_element->getRow()->{$order_column} !== $keep_order) {
                db()->upsertLinked($this->getType(), $this->getId(),
                    $link_element->getType(), $link_element->getId(), false, $keep_order);
            }
            $keep_order++;
        }
        // when the dropped item could not be ordered, it is dropped outside the list, must be unlinked
        if (false === $is_ordered) {
            $dropped_element = db()->fetchElementIdAndTypeBySlug($slug);
            $this->link($dropped_element->type_name, $dropped_element->id, true);
        }
        if (true === $full_feedback) {
            if (!$this->reCache()) {
                $this->addError(sprintf('Uncaching failed for %s, order is wrong', $this->getSlug()));
            }
        }

        return $this->refreshLinked($linkable_type_name, $full_feedback);
    }

    /**
     * Returns an updated array of the supplied $linkable_type_name taking advantage of the
     * fetchLinked() method that only gets the missing items from db
     *
     * @param string $linkable_type_name
     * @param bool $full_feedback
     * @return array
     * @since 0.8.3
     * @since 0.8.16 only output single items for this is for admins only
     */
    protected function refreshLinked(string $linkable_type_name, bool $full_feedback = true): array
    {
        $plural_tag = "__{$linkable_type_name}s__";
        unset($this->row->{$plural_tag});
        if (false === $full_feedback) {
            $id = $this->getId();
            $peat_type = $this->getType();
            $linked_type = new Type($linkable_type_name);
            $relation = $this->getLinkedTypes()->{$linkable_type_name};
            //$relation = 'cross_child';
            $GLOBALS['slugs'] = new \stdClass();

            return db()->fetchElementRowsLinked(
                $peat_type,
                $id,
                $linked_type,
                $relation,
                $this->variant_page_size,
                $this->variant_page_counter
            ) ?: array();
        }
        if (true === $this->fetchLinked()) {
            return $this->getLinked()[$linkable_type_name];
        } else {
            $this->addError(sprintf('->fetchLinked fail for %s', $linkable_type_name));
        }

        return array();
    }

    /**
     * @param int $x_value_id
     * @param int $before_x_value_id
     * @return array
     */
    public function orderXValue(int $x_value_id, int $before_x_value_id): array
    {
        $table_name = "{$this->getType()->tableName()}_x_properties";
        $elements = $this->getLinked()['x_value'];
        if (false === in_array($x_value_id, array_column($elements, 'x_value_id'), true)) {
            $this->addError("x_value $x_value_id does not belong to {$this->getSlug()}");

            return $this->refreshLinked('x_value');
        }
        $keep_order = 1;
        foreach ($elements as $key => $element_row) {
            if (false === is_int($key)) continue;
            if ($element_row->x_value_id === $x_value_id) continue; // don't process the dropped item in the row
            if ($element_row->x_value_id === $before_x_value_id) {
                db()->updateColumns($table_name, array('o' => $keep_order), $x_value_id);
                $keep_order++;
            }
            db()->updateColumns($table_name, array('o' => $keep_order), $element_row->x_value_id);
            $keep_order++;
        }
        unset($this->linked_types);
        if (true !== $this->reCache()) {
            $this->addError(sprintf('Uncaching failed for %s, order is wrong', $this->getSlug()));
        }

        return $this->refreshLinked('x_value');
        //return $this->getLinked()['x_value'];
    }

    public function reCache(): bool
    {
        if (true === isset($this->row->slug)) {
            return db()->reCacheWithWarmup($this->row->slug);
        }

        return false;
    }

    /**
     * Gets the $row of the element as \stdClass ready for json, makes sure the linked types are included
     *
     * @param int $nest_level the depth of the element determines whether linked types are included etc.
     * @return \stdClass the row object including linked types
     */
    public function getOutput(int $nest_level = 0): \stdClass
    {
        //$slug = $this->row->slug ?? null;
        $slug = $this->getPath();
        // @since 0.8.0 get from packed object, only at the level of elements this is cached for the request
        if (isset($GLOBALS['slugs']->{$slug}) && $GLOBALS['slugs']->{$slug}->nest_level <= $nest_level) {
            return (object)array('__ref' => $slug);
        }
        // @since 0.7.1 master template settings for the request are stored in global var
        if (isset($GLOBALS['template_settings'])) {
            $this->nested_max = ($settings = $GLOBALS['template_settings'])->nested_max;
            $this->nested_show_first_only = $settings->nested_show_first_only;
            $this->variant_page_size = $settings->variant_page_size;
        }
        //
        $this->row->nest_level = $nest_level;
        // max nest level can be 1 or 2, 2 is slower but displays more in the linked elements, with tags present in the template
        if ($nest_level < $this->nested_max) {
            $this->nested_level = $nest_level + 1;
            $linked_types = $this->getLinkedTypes(false === $this->include_hidden);
            $this->row->linked_types = $linked_types;
            // from all the linked stuff, put the first one as default one (eg image:slug, image:description etc.)
            foreach ($linked_types as $table_name => $relation) {
                $plural_tag = "__{$table_name}s__";
                if (isset($this->row->{$plural_tag}[0]) && ($el = $this->row->{$plural_tag}[0])) {
                    if (isset($el->__ref)) $el = $GLOBALS['slugs']->{$el->__ref}; // @since 0.8.0
                    $this->addParentTags($el, $table_name);
                }
            }
        }
        // @since 0.8.0 format the property values nicely for output
        if (isset($this->row->__x_values__) && is_array($values = $this->row->__x_values__)) {
            $properties = array();
            foreach ($values as $index => $row) {
                if (false === is_int($index)) continue;
                $property_name = $row->property_slug; // the slug is used for summoning
                if (isset($properties[$property_name])) {
                    $properties[$property_name][] = (object)array('title' => $row->title, 'value' => $row->x_value, 'slug' => $row->slug);
                } else {
                    // make an indexed array containing the objects as formatted for templating
                    $properties[$property_name] = array((object)array('title' => $row->title, 'value' => $row->x_value, 'slug' => $row->slug));
                }
            }
            $this->row->__properties__ = $properties;
        }
        // @since 0.8.19 allow is_published as a shorthand for date_published < now()
        $this->row->is_published = true;
        if (true === isset($this->row->date_published)
            && false !== ($timestamp = strtotime($this->row->date_published))
        ) {
            if ($timestamp > Setup::getNow()) {
                $this->row->is_published = false;
                // and also set it to stale on the specific date so it will in fact be published
                db()->markStaleFrom($slug, $this->row->date_published);
            }
        }
        // getOutput must be after fetchLinked for the parser to take advantage of it
        parent::getOutput(); // updates $this->row
        // @since 0.8.0 packed objects at the level of elements (this level: BaseElement)
        if (true === isset($GLOBALS['slugs'])) {
            $GLOBALS['slugs']->{$slug} = $this->row;

            return (object)array('__ref' => $slug);
        }

        return $this->row;
    }

    /**
     * Returns the full output object like in earlier versions was returned by getOutput
     * @return \stdClass
     * @since 0.8.0
     */
    public function getOutputFull(): \stdClass
    {
        $out = $this->getOutput();
        if (true === isset($out->__ref)) return $GLOBALS['slugs']->{$out->__ref};

        return $out;
    }

    protected function addParentTags(\stdClass $row, string $name_space): void
    { // TODO this is funky, please make it right
        foreach ($row as $column_name => $column_value) {
            if (true === str_contains($column_name, ':')) continue;
            if (is_numeric($column_value) || (is_string($column_value) && strlen($column_value) < 256)) { // @since 0.8.0
                $name = "$name_space:$column_name";
                $this->row->{$name} = $column_value;
            }
        }
    }

    public function setProperties(array $properties = []): void
    {
        if (0 === count($properties)) {
            $this->properties = $properties;

            return;
        }
        /* since 0.8.16 remove nonsense properties so they don’t turn up in the path as well */
        $allowed_properties = db()->fetchPropertiesForInstance();
        $allowed_properties['price_min'] = '';
        $allowed_properties['price_max'] = '';
        foreach ($properties as $name => $values) {
            if (false === isset($allowed_properties[$name])) unset ($properties[$name]);
        }
        // @since 0.32.0 remove nonsense values as well, they are ignored by the filter but would end up in the path (and cache)
        $valid = db()->fetchPropertyValueIds();
        foreach ($properties as $name => $values) {
            $properties[$name] = array_values(array_filter($values, static function ($value) use ($name, $valid) {
                if ('price_min' === $name || 'price_max' === $name) return null !== Help::asFloat($value);

                return isset($valid[$value]);
            }));
            if (0 === count($properties[$name])) unset ($properties[$name]);
        }
        $this->properties = $properties;
    }

    public function getProperties(): array
    {
        return $this->properties ?? array();
    }

    public function getInstanceId(): int
    {
        if (isset(($row = $this->getRow())->instance_id)) {
            return $row->instance_id;
        }
        $this->addError(sprintf('getInstanceId() on type %s called while there was none', $this->type_name));

        return 0; // this will not belong to anything
    }

    /**
     * Gets slug of an element
     * @return string|null the slug of the element
     */
    public function getSlug(): ?string
    {
        if (false === isset($this->row)) $this->handleErrorAndStop('->getSlug() called with no row present');

        return $this->row->slug ?? $this->row->order_number ?? null;
    }

    public function getPath(): string
    {
        return Help::turnIntoPath(explode('/', $this->getSlug()), $this->getProperties());
    }

    public function getRow(): \stdClass
    {
        if (true === isset($this->row->slug)) return $this->row;
        $this->row = parent::getRow();
        if (true === isset($this->row->__ref) && false === isset($this->row->slug)) {
            $this->row = $GLOBALS['slugs']->{$this->row->__ref};
        }

        return $this->row;
    }

    public function saveFile(string $temp_location): bool
    {
        $filename = Help::scanFileAndSaveWhenOk($temp_location);
        if (null === $filename) {
            $this->addError(sprintf(__('Scanning temp file %s failed.', 'peatcms'), $temp_location));

            return false;
        }
        $data['filename_saved'] = $filename;
        $data['extension'] = strtolower(pathinfo($this->row->filename_original, PATHINFO_EXTENSION));

        return $this->update($data);
    }
}