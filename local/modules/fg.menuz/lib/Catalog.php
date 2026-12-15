<?php

/**
 * Каталог штатных пунктов и групп меню Bitrix24.
 *
 * @package FG\Menuz
 */

namespace FG\Menuz;

use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

/**
 * Хранение каталога штатных пунктов и групп, собранного коллектором.
 */
final class Catalog
{
    /** @var string Идентификатор модуля. */
    private const MODULE = "fg.menuz";
    /** @var string Ключ Option с каталогом. */
    private const OPT = "catalog";

    /**
     * Возвращает весь каталог вместе с меткой времени обновления.
     *
     * @return array
     */
    public static function all(): array
    {
        $raw = Option::get(self::MODULE, self::OPT, "");
        $data = $raw === "" ? [] : @unserialize($raw, ["allowed_classes" => false]);
        return is_array($data) ? $data : [];
    }

    /**
     * Сохраняет каталог, дополняя его нативными ссылками смарт-процессов.
     *
     * Ранее собранные sitemap/manual-ссылки сохраняются, если не дублируют нативные.
     *
     * @param array $items  Пункты меню.
     * @param array $groups Группы меню.
     *
     * @return void
     */
    public static function save(array $items, array $groups = []): void
    {
        $clean = [];
        $seen  = [];
        foreach ($items as $it) {
            self::appendItem($clean, $seen, $it);
        }

        // Смарт-процессы и страницы разделов автоматизации могут отсутствовать
        // в личном меню администратора — DOM-сборщик их не видит
        foreach (self::nativeExtraItems() as $it) {
            self::appendItem($clean, $seen, $it);
        }

        // Кнопка обновления штатных пунктов не должна стирать sitemap/manual-ссылки
        $all = self::all();
        $existingItems = isset($all["items"]) && is_array($all["items"]) ? $all["items"] : [];
        $seenLinks = [];
        foreach ($clean as $it) {
            if (!empty($it["link"])) $seenLinks[$it["link"]] = true;
        }
        foreach ($existingItems as $it) {
            $source = (string)($it["source"] ?? "");
            if ($source !== "sitemap" && $source !== "manual") continue;
            $link = trim((string)($it["link"] ?? ""));
            if ($link !== "" && isset($seenLinks[$link])) continue;
            $before = count($clean);
            self::appendItem($clean, $seen, $it);
            if (count($clean) > $before && $link !== "") {
                $seenLinks[$link] = true;
            }
        }

        $gclean = [];
        $gseen  = [];
        foreach ($groups as $g) {
            $gid = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($g["id"] ?? ""));
            $gt  = mb_substr(trim((string)($g["title"] ?? "")), 0, 200);
            if ($gid === "" || $gt === "" || isset($gseen[$gid])) continue;
            $gseen[$gid] = true;
            $gclean[] = ["id" => $gid, "title" => $gt];
        }

        Option::set(self::MODULE, self::OPT, serialize(["ts" => time(), "items" => $clean, "groups" => $gclean]));
    }

    /**
     * Добавляет пункт в очищенный каталог, отбрасывая дубликаты по id.
     *
     * @param array $items Очищенные пункты.
     * @param array $seen  Уже занятые id.
     * @param array $it    Исходный пункт.
     *
     * @return void
     */
    private static function appendItem(array &$items, array &$seen, array $it): void
    {
        $id    = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($it["id"] ?? ""));
        $title = mb_substr(trim((string)($it["title"] ?? "")), 0, 200);
        $link  = mb_substr(trim((string)($it["link"] ?? "")), 0, 500);
        $icon  = trim((string)($it["icon"] ?? ""));
        $counter = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($it["counter"] ?? ""));
        $group = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($it["group"] ?? ""));
        $source = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($it["source"] ?? ""));
        if ($id === "" || $title === "" || isset($seen[$id])) return;

        $seen[$id] = true;
        $row = [
            "id" => $id,
            "title" => $title,
            "link" => $link,
            "icon" => $icon,
            "counter" => $counter,
            "group" => $group,
        ];
        if ($source !== "") {
            $row["source"] = $source;
        }
        $items[] = $row;
    }

    /**
     * Возвращает нативные пункты, недоступные DOM-сборщику меню.
     *
     * Это страницы разделов автоматизации (смарт-процессы, в том числе вида
     * «Объекты») и смарт-процессы, не входящие в такие разделы.
     *
     * @return array
     */
    public static function nativeExtraItems(): array
    {
        $sectionData = self::getCustomSectionItems();

        return array_merge(
            $sectionData["items"],
            self::getSmartProcessItems($sectionData["covered"])
        );
    }

    /**
     * Возвращает доступные текущему пользователю пункты разделов автоматизации
     * и список покрытых ими entityTypeId.
     *
     * @return array
     */
    private static function getCustomSectionItems(): array
    {
        $result = ["items" => [], "covered" => []];
        if (!Loader::includeModule("intranet") || !Loader::includeModule("crm")) return $result;
        if (!class_exists(\Bitrix\Intranet\CustomSection\Manager::class)) return $result;

        $locator = ServiceLocator::getInstance();
        if (!$locator->has("intranet.customSection.manager")) return $result;

        try {
            $manager = $locator->get("intranet.customSection.manager");
        } catch (\Throwable $e) {
            return $result;
        }
        if (!is_object($manager) || !method_exists($manager, "appendSuperLeftMenuSections")) return $result;

        $menu = [];
        try {
            $manager->appendSuperLeftMenuSections($menu);
        } catch (\Throwable $e) {
            return $result;
        }
        if (!is_array($menu) || !$menu) return $result;

        $metaByPath = self::getCustomSectionPageMeta();
        $group = "";
        foreach ($menu as $entry) {
            if (!is_array($entry)) continue;

            $title = trim((string)($entry[0] ?? ""));
            if ($title === "") continue;

            $link = $entry[1] ?? "";
            if (is_object($link) && method_exists($link, "__toString")) {
                $link = (string)$link;
            } else {
                $link = is_string($link) ? $link : "";
            }
            if ($link === "") continue;

            $params = (isset($entry[3]) && is_array($entry[3])) ? $entry[3] : [];
            $menuItemId = (string)($params["menu_item_id"] ?? "");
            $isSection = !empty($params["is_custom_section"]);
            $path = (string)(parse_url($link, PHP_URL_PATH) ?: "");

            if ($isSection) {
                if ($menuItemId === "") $menuItemId = (string)crc32($link);
                if ($menuItemId === "") continue;
                $group = $menuItemId;
                $result["items"][] = [
                    "id" => $menuItemId,
                    "title" => $title,
                    "link" => $link,
                    "icon" => "",
                    "counter" => (string)($params["counter_id"] ?? ""),
                    "group" => "",
                ];
                continue;
            }

            $meta = $metaByPath[$path] ?? null;
            $entityTypeId = $meta["entityTypeId"] ?? null;
            $counter = (string)($meta["counter"] ?? "");

            $pageCode = "";
            if (preg_match('#^/page/([^/]+)/([^/]+)/#', $path, $m)) {
                $pageCode = $m[2];
            }
            if ($entityTypeId === null && preg_match('/^additional_(\d+)$/', $pageCode, $m)) {
                $entityTypeId = (int)$m[1];
                $counter = "crm_custom_page_" . $entityTypeId . "_list";
            }

            // Оставляем только смарт-процессы; системные и произвольные страницы пропускаем
            if ($entityTypeId === null) continue;

            $id = $menuItemId !== "" ? $menuItemId : (string)crc32($link);
            if ($id === "") continue;

            $result["covered"][(int)$entityTypeId] = true;
            $result["items"][] = [
                "id" => $id,
                "title" => $title,
                "link" => $link,
                "icon" => "",
                "counter" => $counter,
                "group" => $group,
            ];
        }

        return $result;
    }

    /**
     * Строит карту страниц разделов CRM: путь -> entityTypeId и counter_id.
     *
     * @return array
     */
    private static function getCustomSectionPageMeta(): array
    {
        $result = [];
        $locator = ServiceLocator::getInstance();
        if (!$locator->has("intranet.customSection.repository")) return $result;

        try {
            $repository = $locator->get("intranet.customSection.repository");
        } catch (\Throwable $e) {
            return $result;
        }
        if (!is_object($repository) || !method_exists($repository, "getCustomSections")) return $result;

        try {
            $sections = $repository->getCustomSections();
        } catch (\Throwable $e) {
            return $result;
        }

        $provider = new \Bitrix\Crm\Integration\Intranet\CustomSectionProvider();
        foreach ($sections as $section) {
            $sectionCode = (string)$section->getCode();
            foreach ($section->getPages() as $page) {
                if ((string)$page->getModuleId() !== "crm") continue;

                $settings = (string)$page->getSettings();
                $entityTypeId = null;
                if (preg_match('/^(\d+)_list$/', $settings, $m)) {
                    $entityTypeId = (int)$m[1];
                }

                $counter = "";
                if ($entityTypeId !== null) {
                    try {
                        $counter = (string)$provider->getCounterId($settings);
                    } catch (\Throwable $e) {
                        $counter = "";
                    }
                    if ($counter === "" || !preg_match('/^[a-zA-Z0-9_-]+$/', $counter)) {
                        $counter = "crm_custom_page_" . $entityTypeId . "_list";
                    }
                }

                $url = \Bitrix\Crm\Integration\IntranetManager::getUrlForCustomSectionPage(
                    $sectionCode,
                    (string)$page->getCode()
                );
                if (!$url) continue;

                $path = (string)(parse_url((string)$url, PHP_URL_PATH) ?: "");
                if ($path === "") continue;

                $result[$path] = [
                    "entityTypeId" => $entityTypeId,
                    "counter" => $counter,
                ];
            }
        }

        return $result;
    }

    /**
     * Возвращает нативные ссылки смарт-процессов вне доступных разделов автоматизации.
     *
     * @param array $covered Уже покрытые entityTypeId.
     *
     * @return array
     */
    private static function getSmartProcessItems(array $covered): array
    {
        $result = [];
        if (!Loader::includeModule("crm") || !class_exists(\Bitrix\Crm\Service\Container::class)) return $result;

        global $USER;
        $userId = is_object($USER) ? (int)$USER->GetID() : 0;

        try {
            $container = \Bitrix\Crm\Service\Container::getInstance();
            $typesMap = $container->getDynamicTypesMap();
            $typesMap->load(["isLoadStages" => false, "isLoadCategories" => true]);
            $types = $typesMap->getTypes();
            $router = $container->getRouter();
            $permissions = $container->getUserPermissions($userId);
        } catch (\Throwable $e) {
            return $result;
        }

        foreach ($types as $type) {
            try {
                $entityTypeId = (int)$type->getEntityTypeId();
                if ($entityTypeId <= 0 || isset($covered[$entityTypeId])) continue;
                if (!$permissions->entityType()->canReadItems($entityTypeId)) continue;

                $url = $router->getItemListUrlInCurrentView($entityTypeId);
                if (!$url) continue;
                $link = (string)$url;
                if ($link === "") continue;

                $counter = "";
                try {
                    $factory = $container->getFactory($entityTypeId);
                    if (
                        $factory
                        && $factory->getCountersSettings()->isCounterTypeEnabled(
                            \Bitrix\Crm\Counter\EntityCounterType::ALL
                        )
                    ) {
                        $counterObj = \Bitrix\Crm\Counter\EntityCounterFactory::create(
                            $entityTypeId,
                            \Bitrix\Crm\Counter\EntityCounterType::ALL,
                            $userId
                        );
                        $code = (string)$counterObj->getCode();
                        if ($code !== "" && preg_match('/^[a-zA-Z0-9_-]+$/', $code)) {
                            $counter = $code;
                        }
                    }
                } catch (\Throwable $e) {
                    $counter = "";
                }

                $result[] = [
                    "id" => (string)crc32($link),
                    "title" => (string)$type->getTitle(),
                    "link" => $link,
                    "icon" => "",
                    "counter" => $counter,
                    "group" => "",
                ];
            } catch (\Throwable $e) {
                continue;
            }
        }

        return $result;
    }

    /**
     * Добавляет новые пункты к каталогу из sitemap или ручного ввода с дедупликацией.
     *
     * @param array  $items  Новые пункты в формате ["link" => ..., "title" => ..., "source" => ...].
     * @param string $source Метка источника, например "sitemap".
     *
     * @return int Количество добавленных пунктов.
     */
    public static function saveExtra(array $items, string $source = "extra"): int
    {
        $all = self::all();
        $existing = [];
        $existingUrl = [];
        if (isset($all["items"]) && is_array($all["items"])) {
            foreach ($all["items"] as $it) {
                if (!empty($it["id"]))   $existing[$it["id"]] = true;
                if (!empty($it["link"])) $existingUrl[$it["link"]] = true;
            }
        }

        $clean = [];
        $added = 0;
        foreach ($items as $it) {
            $link  = mb_substr(trim((string)($it["link"] ?? "")), 0, 500);
            $title = mb_substr(trim((string)($it["title"] ?? "")), 0, 200);
            if ($link === "" || $title === "") continue;

            // Пропустить, если ссылка уже есть в каталоге (любой источник)
            if (isset($existingUrl[$link])) continue;

            $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($it["id"] ?? ""));
            if ($id === "") {
                $id = "sitemap_" . substr(md5($link), 0, 12);
            }
            if (isset($existing[$id])) continue;

            $clean[] = [
                "id"      => $id,
                "title"   => $title,
                "link"    => $link,
                "icon"    => trim((string)($it["icon"] ?? "")),
                "counter" => "",
                "group"   => "",
                "source"  => $source,
            ];
            $existing[$id] = true;
            $existingUrl[$link] = true;
            $added++;
        }

        if (!$clean) return 0;

        $merged = isset($all["items"]) && is_array($all["items"]) ? $all["items"] : [];
        foreach ($clean as $c) $merged[] = $c;

        $groups = isset($all["groups"]) && is_array($all["groups"]) ? $all["groups"] : [];
        Option::set(self::MODULE, self::OPT, serialize([
            "ts"     => time(),
            "items"  => $merged,
            "groups" => $groups,
        ]));

        return $added;
    }

    /**
     * Возвращает список штатных групп.
     *
     * @return array
     */
    public static function groups(): array
    {
        $all = self::all();
        return isset($all["groups"]) && is_array($all["groups"]) ? $all["groups"] : [];
    }

    /**
     * Возвращает все пункты каталога в сыром виде: штатные, sitemap и manual.
     *
     * @return array
     */
    public static function items(): array
    {
        $all = self::all();
        if (isset($all["items"]) && is_array($all["items"])) {
            return $all["items"];
        }
        // Поддержка старого формата без обёртки "items"
        if (is_array($all) && isset($all[0])) {
            return $all;
        }
        return [];
    }

    /**
     * Возвращает только штатные пункты каталога, без sitemap и manual.
     *
     * @return array
     */
    public static function itemsNative(): array
    {
        $all = self::items();
        $out = [];
        foreach ($all as $it) {
            $src = (string)($it["source"] ?? "");
            if ($src === "sitemap" || $src === "manual") continue;
            $out[] = $it;
        }
        return $out;
    }

    /**
     * Нормализует пункт меню из любого источника к единому формату.
     *
     * @param array  $it     Пункт в любом из форматов.
     * @param string $source Источник по умолчанию, если в пункте нет source.
     *
     * @return array
     */
    public static function normalizeItem(array $it, string $source = ""): array
    {
        $link = (string)($it["link"] ?? ($it["url"] ?? ""));
        $sort = $it["sort"] ?? null;
        if ($sort === "" || $sort === null) {
            $sort = null;
        } else {
            $sort = (int)$sort;
        }

        return [
            "id"      => (string)($it["id"] ?? ""),
            "title"   => (string)($it["title"] ?? ""),
            "link"    => $link,
            "icon"    => (string)($it["icon"] ?? ""),
            "counter" => (string)($it["counter"] ?? ""),
            "sort"    => $sort,
            "source"  => (string)($it["source"] ?? $source),
            "flat"    => true,
            "addUrl"  => (string)($it["add_url"] ?? ($it["addUrl"] ?? "")),
            "slider"  => (!empty($it["slider"]) && $it["slider"] === "Y") ? "Y" : "N",
        ];
    }

    /**
     * Возвращает все пункты каталога в едином формате.
     *
     * @return array
     */
    public static function allItems(): array
    {
        return array_map(
            static fn(array $it) => self::normalizeItem($it, (string)($it["source"] ?? "native")),
            self::items()
        );
    }

    /**
     * Возвращает только штатные пункты каталога в едином формате.
     *
     * @return array
     */
    public static function nativeItems(): array
    {
        return array_map(
            static fn(array $it) => self::normalizeItem($it, "native"),
            self::itemsNative()
        );
    }

    /**
     * Возвращает стабильный id корневого пункта, генерируя его из хэша ссылки при отсутствии.
     *
     * @param array $it Пункт из root_items.
     *
     * @return string
     */
    public static function rootId(array $it): string
    {
        $id = (string)($it["id"] ?? "");
        if ($id !== "") return $id;
        $link = (string)($it["link"] ?? ($it["url"] ?? ""));
        return "fgz_root_" . substr(md5($link), 0, 12);
    }
}
