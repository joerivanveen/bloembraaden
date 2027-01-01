<?php
declare(strict_types=1);

namespace Bloembraaden;
class Search extends BaseElement
{
    protected bool $admin = false;
    protected int $result_count = 0;
    public const MIN_TERM_LENGTH = 3;
    private const MAX_FILTER_FILES = 2000; // per instance, see getRelevantPropertyValuesAndPrices()

    public function __construct(?\stdClass $row = null)
    {
        parent::__construct($row);
        $this->type_name = 'search';
        if (null === $this->row) $this->row = new \stdClass();
    }

    public function getResultCount(): int
    {
        return $this->result_count;
    }

    /**
     * @param array $terms
     * @param int|null $hydrate_until null means hydrate all,
     * positive int means hydrate only if less than $hydrate_until items are found
     * negative int will limit search results to that quantity (abs) and hydrate
     * @param array $types
     * @param bool $ignore_types
     */
    public function findWeighted(array $terms, ?int $hydrate_until = null, array $types = array(), bool $ignore_types = true): void
    {
        // search queries are also cached by path! when result_count > 0.
        $terms = $this->cleanTerms($terms);
        $properties = $this->getProperties();
        $this->row->item_count = 0;
        $this->row->content = 'Bloembraaden searched for these terms: `' . var_export($terms, true) .
            "\n` and these properties: `" . var_export($properties, true) . '`';
        // set template_id to default search template, if necessary (and if it exists)
        if (false === isset($this->row->template_id)) {
            $this->row->template_id = db()->getDefaultTemplateIdFor('search');
        }
        $template_settings = $this->getAndSetTemplateSettings();
        //
        $clean_types = array();
        $avail_types = DB::TYPES_WITH_CI_AI;
        if (false === $ignore_types) { // collect the passed types to be used in the search functionality
            foreach ($types as $index => $type_name) {
                if (true === in_array($type_name, $avail_types)) {
                    $clean_types[] = $type_name;
                }
            }
        } else { // we want to exclude the passed types, so collect all the other types
            foreach ($avail_types as $index => $type_name) {
                if (false === in_array($type_name, $types)) {
                    $clean_types[] = $type_name;
                }
            }
        }
        // @since 0.12.0 get results from ci_ai table
        $results = $this->getResults($terms, $clean_types);
        // @since 0.32.0 leave out variants and pages that do not have the requested property values before loading them
        if (0 < count($properties)) $results = db()->filterResultsByProperties($results, $properties);
        $item_count = count($results);
        if (null === $hydrate_until || $item_count <= $hydrate_until || $hydrate_until < 0) {
            $hydrate_until = (null === $hydrate_until) ? $item_count : abs($hydrate_until);
            // make elements from results
            foreach ($results as $i => $result) {
                $type_name = $result->type_name;
                if ('variant' === $type_name // TODO implement page size for other than variants
                    && isset($this->row->__variants__)
                    && count($this->row->__variants__) > $template_settings->variant_page_size) {
                    continue;
                }
                // TODO this is a performance bottleneck, we need to be able to filter the items before getting output / from the db, or get the properties + price quickly in 1 go
                // maybe look at getRelevantPropertyValuesAndPrices for inspiration
                // @since 0.23.1 use cache for individual elements reducing queries
                if (null !== ($output = db()->cached($result->slug))) {
                    $output = $output->slugs->{$output->__ref}; // get output full
                    // prevent search results in search results, probably the original item is offline
                    if ('search' === $output->type_name) continue;
                } else { // go for the even slower version :-(
                    if (null === ($element = (new Type($type_name))->getElement()->fetchById($result->id))) continue;
                    $output = $element->getOutputFull();
                }
                // only include if the price is within range
                // @since 0.32.0 property values are already filtered by DB::filterResultsByProperties above
                $all_properties_present = true;
                if (true === isset($output->__x_values__)) {
                    foreach ($properties as $property => $property_values) {
                        if ('price_max' === $property && true === isset($property_values[0])) {
                            if (true === isset($output->price) &&
                                Help::asFloat($property_values[0]) < Help::asFloat($output->price)
                            ) {
                                $all_properties_present = false;
                                break;
                            }
                        } elseif ('price_min' === $property && true === isset($property_values[0])) {
                            if (true === isset($output->price) &&
                                Help::asFloat($output->price) < Help::asFloat($property_values[0])
                            ) {
                                $all_properties_present = false;
                                break;
                            }
                        }
                    }
                }
                //$output = null;
                if ($all_properties_present) {
                    $plural = "__{$type_name}s__";
                    if (false === isset($this->row->{$plural})) $this->row->{$plural} = array();
                    $this->row->{$plural}[] = $output;//$element->getOutput();
                    $this->row->item_count += 1;
                }
                unset($output);
                if ($this->row->item_count === $hydrate_until) break;
            }
            if (true === isset($terms[0]) && 'not_online' !== $terms[0]) $this->result_count = $this->row->item_count; // means it will be cached if > 0
        } else {
            $this->row->item_count = $item_count;
        }
        $this->row->slug = implode('/', $terms);
        foreach ($terms as $index => $term) {
            if ('price_from' === $term) {
                $terms[$index] = __('price_from', 'peatcms');
            } else {
                $terms[$index] = Help::slugify($term);
            }
        }
        $this->row->title = ucfirst(implode(' ', $terms));
        // finally set the results list
        $this->row->__results__ = $results;
    }

    private function getResults(array $clean_terms, array $clean_types): array
    {
        // unfortunately special cases (findElementResults is faster esp. for variant):
        if ((1 === count($clean_types) && 'variant' === $clean_types[0])
            || 0 < count(array_filter($clean_terms, static function ($item) {
                return in_array($item, array('not_online', 'price_from'));
            }))
        ) {
            return db()->findElementResults('variant', $clean_terms, $this->getProperties());
        }

        return db()->findCiAi($clean_terms, $clean_types, static function (string $haystack, array $needles): float {
            // the getWeight function
            $weight = 0.0;
            foreach ($needles as $index => $needle) {
                $one = count(explode($needle, $haystack));
                $two = strpos($haystack, $needle) + 1;
                $weight += $one / $two;
            }

            return $weight;
        }) ?? array();
    }

    public function pageVariants(int $variant_page): int
    {
        // search does not do paging at all
        return 0;
    }

    public function cleanTerms(array $terms): array
    {
        $terms = array_map('strtolower', array_values(array_unique($terms)));
        if (1 < count($terms) && true === isset($this->row->slug)) {
            if ($terms[0] === $this->row->slug) unset($terms[0]);
        }
        // todo swap alternatives for correct entries
        // todo remove stop words
        // order the terms following a fixed way, currently alphabetically
        usort($terms, function ($a, $b) {
            if (is_numeric($a) && !is_numeric($b))
                return 1;
            elseif (!is_numeric($a) && is_numeric($b))
                return -1;
            else
                return ($a < $b) ? -1 : 1;
        });

        return array_values(array_map(static function ($term) {
            return Help::removeAccents($term);
        }, array_filter($terms, static function ($term) {
            return strlen($term) >= self::MIN_TERM_LENGTH;
        })));
    }

    /**
     * Based on the path this will load all possible property values
     * meanwhile, for each path this is cached
     *
     * @param string $path
     * @param ?int $instance_id
     * @param bool $rewrite
     * @return array
     * @since 0.8.12
     */
    public function getRelevantPropertyValuesAndPrices(string $path, ?int $instance_id = null, bool $rewrite = false): array
    {
        $instance_id = $instance_id ?? Setup::$instance_id;
        $filename = Setup::$DBCACHE . "filter/$instance_id/" . md5($path) . '.serialized';
        // @since 0.32.0 the files are for visitors only, admins get the values fresh including offline items
        $admin = (true === defined('ADMIN') && true === ADMIN);
        if (false === $admin && true === file_exists($filename) && false === $rewrite) {
            // @since 0.32.0 same age rules as cached search pages: refreshed in the background when old, regenerated when too old
            $age_in_minutes = (time() - filemtime($filename)) / 60;
            if ($age_in_minutes < Setup::$SEARCH_CACHE_MAX_MINUTES
                && false !== ($obj = unserialize(file_get_contents($filename)))
            ) {
                // the 5-minute job refreshes files with a marker, the marker holds the path since the filename is a hash
                if ($age_in_minutes > Setup::$SEARCH_CACHE_REFRESH_MINUTES && false === file_exists("$filename.refresh")) {
                    file_put_contents("$filename.refresh", $path, LOCK_EX);
                }

                return $obj;
            }
            unlink($filename);
        }
        //
        $containing_folder = dirname($filename);
        if (false === $admin && false === file_exists($containing_folder)) {
            mkdir($containing_folder, 0755);
        }
        //
        $resolver = new Resolver($path, $instance_id);
        // @since 0.12.0
        $this->setProperties($resolver->getProperties());
        $variant_ids = $this->getAllVariantIds($resolver->getTerms());
        $return_arr = array();
        // with all the variant_ids -> get all the appropriate property values that may be shown and return them
        $return_arr['property_values'] = db()->fetchAllPossiblePropertyValues($variant_ids);
        // and get the prices
        $return_arr['prices'] = db()->fetchAllPricesAsInts($variant_ids);
        // cache the values as a file, the path comes from the visitor so limit the number of files
        if (false === $admin
            && (true === $rewrite || self::MAX_FILTER_FILES > count(scandir($containing_folder) ?: array()))
        ) {
            file_put_contents($filename, serialize($return_arr), LOCK_EX); // overwrites by default
        }

        return $return_arr;
    }

    /**
     * @param array $terms
     * @return array
     * @since 0.8.12
     */
    private function getAllVariantIds(array $terms): array
    {
        if (0 === count($terms)) return array();
        // probably when one term is present this is a property or a property_value
        if (1 === count($terms)) {
            if (($row = db()->fetchElementIdAndTypeBySlug($terms[0])) && 'search' !== $row->type_name) {
                // only when we definitely found an element for this slug, try to get all attached variants
                return db()->fetchAllVariantIdsFor($row->type_name, $row->id, $this->getProperties());
            }
        }
        $results = db()->findElementResults('variant', $terms, $this->getProperties());

        $ids = array();
        foreach ($results as $key => $row) {
            $ids[] = $row->id;
        }

        return $ids;
    }

    /**
     * set the search object to admin, so you can load the tables etc.
     * @since 0.7.0
     */
    public function setForAdmin()
    {
        $this->admin = true;
    }

    /**
     * @param array $terms
     * @param int $variant_id
     * @param int $quantity
     * @return array
     */
    public function getRelatedForVariant(array $terms, int $variant_id, int $quantity = 8): array
    {
        $variant_ids_show = db()->fetchRelatedVariantIds($variant_id);
        if ($terms) {
            $variant_ids_term = $this->getAllVariantIds($terms);
            $variant_ids_show = array_intersect($variant_ids_show, $variant_ids_term);
            if (count($variant_ids_show) < $quantity) { // add some variants from the terms to the suggested ones
                $variant_ids_show = array_merge($variant_ids_show, $variant_ids_term);
            }
        } elseif (count($variant_ids_show) < $quantity
            && null !== ($variant = db()->fetchElementRow(new Type('variant'), $variant_id))
        ) {
            // @since 0.32.1 only the first $quantity are shown, at most count($variant_ids_show) of those are already in it,
            // plus one for the variant itself, which is in its own serie
            $by_serie = db()->fetchAllVariantIdsFor('serie', (int)$variant->serie_id, $this->getProperties(), $quantity + 1);
            $to_add = array_diff($by_serie, $variant_ids_show);
            $variant_ids_show = array_merge($variant_ids_show, $to_add);
        }

        // @since 0.32.1 exclude the variant itself (again)
        return $this->getVariantsByIds($variant_ids_show, array($variant_id), $quantity);
    }

    /**
     * @param int $page_id
     * @param int $quantity
     * @return array indexed array holding pages that are not the directly linked pages of page_id
     * @since 0.8.18
     */
    public function getRelatedForPage(int $page_id, int $quantity = 8): array
    {
        $not_in = array($page_id);
        $linked_pages = db()->fetchElementRowsLinked(
            new Type('page'), $page_id, new Type('page'), 'cross_parent', 0, 0
        );
        foreach ($linked_pages as $index => $row) {
            $not_in[] = $row->page_id;
        }
        $linked_pages = null;
        // @since 0.32.2 only pages visitors can see, including not those published in the future
        $rows = db()->findElementsFiltered(new Type('page'), array(), $not_in, true, $quantity);

        return $this->outputRows($rows, 'page');
    }

    /**
     * @param string $shoppinglist_name
     * @param int $quantity
     * @return array indexed array holding variants
     * @since 0.5.15
     */
    public function getRelatedForShoppinglist(string $shoppinglist_name, int $quantity = 8): array
    {
        $list = (new Shoppinglist($shoppinglist_name))->getRows(); // ordered from old to new by default
        if (count(($props = $this->getProperties())) > 0) {
            $variant_ids_show = $this->getAllVariantIds(array_keys($props));
            $variant_ids_in_list = array_map(static function ($item) {
                return $item->variant_id;
            }, $list);
        } else {
            // this case is for the original shopping cart page
            // walk in reverse so the newest item gets the most attention
            $index = count($list);
            $variant_ids_collect = array();
            $variant_ids_in_list = array();
            $variant_ids_show = array();
            if (0 === $index) {
                $variant_ids_show = db()->listVariantIds($quantity);
            } else {
                while ($index && count($variant_ids_show) < $quantity) {
                    --$index;
                    $variant_ids_in_list[] = ($variant_id = $list[$index]->variant_id);
                    $variant_ids_collect = array_merge(db()->fetchRelatedVariantIds($variant_id), $variant_ids_collect);
                    // exclude the variants that are already in the shoppinglist and reindex the array
                    $variant_ids_show = array_values(array_diff($variant_ids_collect, $variant_ids_in_list));
                }
            }
        }

        return $this->getVariantsByIds($variant_ids_show, $variant_ids_in_list, $quantity);
    }

    /**
     * @param array $in
     * @param array $not_in
     * @param int $fixed_quantity
     * @return array Indexed array holding a fixed amount of ‘out’ variant objects, or less if there aren't enough
     * @since 0.5.15
     */
    private function getVariantsByIds(array $in, array $not_in, int $fixed_quantity): array
    {
        $in = array_values(array_diff($in, $not_in)); // allow $in array containing id’s from $not_in, filter that here
        // @since 0.32.1 only the first $fixed_quantity are shown, so only fetch those rows
        if (0 < $fixed_quantity) $in = array_slice($in, 0, $fixed_quantity);
        if (0 === count($in)) return array();
        // @since 0.32.2 only variants visitors can see, the same rules as other suggestions
        $rows = db()->findElementsFiltered(new Type('variant'), array(), $in, false, count($in));
        // @since 0.21.0 order by the original array
        $sorted = array(); // todo expensive filtering :-(
        foreach ($in as $index => $id) {
            if ($index === $fixed_quantity) break;
            foreach ($rows as $row_index => $row) {
                if ($id === $row->variant_id) {
                    $sorted[] = $row;
                    break;
                }
            }
        }
        $rows = null;

        return $this->outputRows($sorted, 'variant');
    }

    public function suggestPages(array $terms = array(), int $limit = 8): array
    {
        $rows = db()->findElementsFiltered(new Type('page'), $this->getProperties());

        if ($limit > 0) array_splice($rows, $limit); // $limit > 0 means you want to cut off the results there

        return $this->outputRows($rows, 'page');
    }

    private function outputRows(array $rows, string $type_name): array
    {
        if (0 === count($rows)) return array();
        $peat_type = new Type($type_name);
        // now you have the single ones, make objects from them
        foreach ($rows as $index => $row) {
            if (isset($row->__ref)) continue; // already an object
            //$rows[$index] = $peat_type->getElement($row)->getOutput();
            if (null === ($out = db()->cached($row->slug))) {
                $out = $peat_type->getElement($row)->cacheOutputObject(true);
            }
            $rows[$index] = $out;
        }

        return $rows;
    }

    public function completeRowForOutput(): void
    {
        if (true === isset($this->row->slug) && 0 < count(($properties = $this->getProperties()))) {
            $this->row->slug = Help::turnIntoPath(explode('/', $this->row->slug), $properties);
        }
        if (0 < $this->result_count) {
            $this->row->can_be_found = true;
        }
    }

    public function getId(): int
    {
        return 0; // search has no id
    }

    /**
     * @return \stdClass|null
     * @since always
     */
    public function getTableInfoForOutput(): ?\stdClass
    {
        return null; // search doesn't have table_info
    }
}