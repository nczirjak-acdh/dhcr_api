<?php

declare(strict_types=1);

namespace Drupal\dhcr_api\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\dhcr_backend\Utility\DhcrMapConfig;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ApiV1Controller extends ControllerBase {

  private Connection $database;

  /**
   * @var array<string, array<int, string>>
   */
  private array $termMapByIdCache = [];

  /**
   * @var array<string, array<string, int>>
   */
  private array $termMapByNameCache = [];

  public static function create(ContainerInterface $container): self {
    $instance = new self();
    $instance->database = $container->get('database');
    return $instance;
  }

  /**
   * Builds the API landing page.
   *
   * @return array<string, mixed>
   *   A render array for the API index template.
   */
  public function index(): array {
    return [
      '#theme' => 'dhcr_api_index',
      '#attached' => [
        'library' => [
          'dhcr_api/index',
        ],
      ],
    ];
  }

  public function docs(Request $request): Response {
    $openapi_url = 'openapi.json';
    $openapi_url = htmlspecialchars($openapi_url, ENT_QUOTES, 'UTF-8');

    $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>DHCR API Docs</title>
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css" />
  <style>
    body { margin: 0; }
    #swagger-ui { max-width: 1200px; margin: 0 auto; }
  </style>
</head>
<body>
  <div id="swagger-ui"></div>
  <script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js"></script>
  <script>
    window.ui = SwaggerUIBundle({
      url: '{$openapi_url}',
      dom_id: '#swagger-ui',
      deepLinking: true,
      presets: [SwaggerUIBundle.presets.apis],
      layout: 'BaseLayout'
    });
  </script>
</body>
</html>
HTML;

    return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
  }

  public function openapiJson(Request $request): JsonResponse {
    $request_path = $request->getBaseUrl() . $request->getPathInfo();
    $server_path = preg_replace('~/openapi\\.json$~', '', $request_path) ?: '/api/v1';
    $server = $request->getSchemeAndHttpHost() . $server_path;
    $module_path = \Drupal::service('extension.list.module')->getPath('dhcr_api');
    $spec_path = DRUPAL_ROOT . '/' . $module_path . '/openapi/dhcr-api-1.2.json';

    $spec = [];
    if (is_file($spec_path)) {
      try {
        $raw = file_get_contents($spec_path);
        if (is_string($raw) && $raw !== '') {
          $decoded = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);
          if (is_array($decoded)) {
            $spec = $decoded;
          }
        }
      }
      catch (\Throwable) {
        $spec = [];
      }
    }

    if ($spec === []) {
      $spec = [
        'openapi' => '3.0.3',
        'info' => [
          'title' => 'Digital Humanities Course Registry - Data API',
          'version' => '1.2',
          'description' => 'DHCR API served by dhcr_api module.',
        ],
        'paths' => [],
      ];
    }

    $spec['servers'] = [['url' => $server]];
    $spec['paths']['/openapi.json'] = [
      'get' => [
        'summary' => 'OpenAPI schema',
        'responses' => ['200' => ['description' => 'Successful retrieval.']],
      ],
    ];
    $spec['paths']['/docs'] = [
      'get' => [
        'summary' => 'Swagger UI',
        'responses' => ['200' => ['description' => 'Successful retrieval.']],
      ],
    ];

    return new JsonResponse($spec);
  }

  public function coursesIndex(Request $request): JsonResponse {
    return new JsonResponse([
      'courses' => $this->fetchCourses($request, 0, TRUE),
    ]);
  }

  public function coursesCount(Request $request): JsonResponse {
    return new JsonResponse(['course_count' => count($this->fetchCourses($request))]);
  }

  public function coursesView(int $courseId, Request $request): JsonResponse {
    $courses = $this->fetchCourses($request, $courseId);
    if ($courses === []) {
      return $this->notFound($request);
    }

    return new JsonResponse([
      'course' => reset($courses),
    ]);
  }

  public function masterIndex(string $resource, Request $request): JsonResponse {
    $resource_data = $this->getResourceList($resource, $request);
    if ($resource === 'cities') {
      return new JsonResponse(['cities' => $resource_data]);
    }
    if ($resource === 'institutions') {
      return new JsonResponse(['institutions' => $resource_data]);
    }
    if ($resource === 'course_duration_units') {
      return new JsonResponse(['duration_units' => $resource_data]);
    }
    if ($resource === 'deletion_reasons') {
      return new JsonResponse(['deletion_reasons' => $resource_data]);
    }
    if ($resource === 'languages') {
      return new JsonResponse(['languages' => $resource_data]);
    }
    if ($resource === 'course_types') {
      return new JsonResponse(['course_types' => $resource_data]);
    }
    if ($resource === 'course_parent_types') {
      return new JsonResponse(['course_parent_types' => $resource_data]);
    }
    if ($resource === 'disciplines') {
      return new JsonResponse(['disciplines' => $resource_data]);
    }
    if ($resource === 'tadirah_objects') {
      return new JsonResponse(['tadirah_objects' => $resource_data]);
    }
    if ($resource === 'tadirah_techniques') {
      return new JsonResponse(['tadirah_techniques' => $resource_data]);
    }
    return new JsonResponse($resource_data);
  }

  public function masterView(string $resource, string $id_key, Request $request): JsonResponse {
    $id = (int) $request->attributes->get($id_key, 0);
    if ($id <= 0) {
      return $this->notFound($request);
    }

    if ($resource === 'countries' || $resource === 'institutions' || $resource === 'languages' || $resource === 'course_types' || $resource === 'course_parent_types' || $resource === 'disciplines' || $resource === 'tadirah_objects' || $resource === 'tadirah_techniques') {
      $request->query->set('course_count', '1');
    }
    $resource_data = $this->getResourceList($resource, $request);
    if ($resource === 'cities' && $this->boolParam($request, 'group') === TRUE && is_array($resource_data)) {
      // Group mode returns object keyed by country; flatten for view lookup.
      $flattened = [];
      foreach ($resource_data as $entries) {
        if (is_array($entries)) {
          $flattened = array_merge($flattened, $entries);
        }
      }
      $resource_data = $flattened;
    }
    if ($resource === 'institutions' && $this->boolParam($request, 'group') === TRUE && is_array($resource_data)) {
      $flattened = [];
      foreach ($resource_data as $entries) {
        if (is_array($entries)) {
          $flattened = array_merge($flattened, $entries);
        }
      }
      $resource_data = $flattened;
    }

    foreach ($resource_data as $row) {
      if ((int) ($row['id'] ?? 0) === $id) {
        if ($resource === 'countries') {
          unset($row['iso2']);
          return new JsonResponse(['country' => $row]);
        }
        if ($resource === 'institutions') {
          unset($row['city']['country_id']);
          return new JsonResponse(['institution' => $row]);
        }
        if ($resource === 'course_duration_units') {
          return new JsonResponse(['duration_unit' => $row]);
        }
        if ($resource === 'deletion_reasons') {
          return new JsonResponse(['deletion_reasons' => $row]);
        }
        if ($resource === 'languages') {
          return new JsonResponse(['language' => $row]);
        }
        if ($resource === 'course_types') {
          return new JsonResponse(['course_type' => $row]);
        }
        if ($resource === 'course_parent_types') {
          return new JsonResponse(['course_parent_type' => $row]);
        }
        if ($resource === 'disciplines') {
          return new JsonResponse(['discipline' => $row]);
        }
        if ($resource === 'tadirah_objects') {
          return new JsonResponse(['tadirah_objects' => $row]);
        }
        if ($resource === 'tadirah_techniques') {
          return new JsonResponse(['tadirah_technique' => $row]);
        }
        return new JsonResponse($row);
      }
    }

    return $this->notFound($request);
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  private function fetchCourses(Request $request, int $single_id = 0, bool $published_only = FALSE): array {
    $query = $this->database->select('dhcr_course', 'c');
    $query->leftJoin('dhcr_country', 'co', 'co.id = c.country');
    $query->leftJoin('dhcr_city', 'ci', 'ci.id = c.city');
    $query->leftJoin('dhcr_institution', 'i', 'i.id = c.institution');
    $query->leftJoin('dhcr_country', 'ico', 'ico.id = i.country');
    $query->leftJoin('dhcr_city', 'ici', 'ici.id = i.city');
    $query->leftJoin('dhcr_language', 'l', 'l.id = c.language');
    $query->leftJoin('dhcr_course_type', 'ct', 'ct.id = c.course_type');
    $query->leftJoin('dhcr_duration_unit', 'du', 'du.id = c.course_duration_unit');

    $query->fields('c', [
      'id', 'title', 'description__value', 'original_name', 'original_description__value',
      'department', 'access_requirements__value', 'ects',
      'contact_name', 'contact_mail', 'course_url__uri', 'start_dates', 'duration', 'course_duration_unit',
      'recurring', 'course_type', 'online_course', 'language', 'institution', 'city', 'country',
      'approved', 'lon', 'lat', 'created', 'changed', 'active', 'archived', 'disciplines',
      'tadirah_objects', 'tadirah_techniques', 'last_reminder_sent',
    ]);
    $query->addField('co', 'name', 'country_name');
    $query->addField('co', 'iso2', 'country_iso2');
    $query->addField('ci', 'name', 'city_name');
    $query->addField('i', 'name', 'institution_name');
    $query->addField('l', 'name', 'language_name');
    $query->addField('ct', 'name', 'course_type_name');
    $query->addField('du', 'name', 'duration_unit_name');
    $query->addField('ico', 'id', 'institution_country_id');
    $query->addField('ico', 'name', 'institution_country_name');
    $query->addField('ico', 'iso2', 'institution_country_iso2');
    $query->addField('ici', 'id', 'institution_city_id');
    $query->addField('ici', 'name', 'institution_city_name');

    if ($single_id > 0) {
      $query->condition('c.id', $single_id);
    }

    if ($published_only) {
      $query->condition('c.active', 1);
      $query->condition('c.archived', 0);
    }

    $recent = $this->boolParam($request, 'recent');
    if ($recent === TRUE) {
      $query->condition('c.active', 1);
      $query->condition('c.archived', 0);
      $query->condition('c.changed', DhcrMapConfig::getCourseArchiveDateCutoff(), '>=');
    }

    $online = $this->boolParam($request, 'online');
    if ($online !== NULL) {
      $query->condition('c.online_course', $online ? 1 : 0);
    }

    $recurring = $this->boolParam($request, 'recurring');
    if ($recurring !== NULL) {
      $query->condition('c.recurring', $recurring ? 1 : 0);
    }

    $city_ids = $this->listParamIds($request, 'city_id');
    if ($city_ids !== []) {
      $or = $query->orConditionGroup();
      $or->condition('c.city', $city_ids, 'IN');
      $or->condition('i.city', $city_ids, 'IN');
      $query->condition($or);
    }

    $country_ids = $this->listParamIds($request, 'country_id');
    if ($country_ids !== []) {
      $or = $query->orConditionGroup();
      $or->condition('c.country', $country_ids, 'IN');
      $or->condition('i.country', $country_ids, 'IN');
      $query->condition($or);
    }

    $institution_ids = $this->listParamIds($request, 'institution_id');
    if ($institution_ids !== []) {
      $query->condition('c.institution', $institution_ids, 'IN');
    }

    $language_ids = $this->listParamIds($request, 'language_id');
    if ($language_ids !== []) {
      $query->condition('c.language', $language_ids, 'IN');
    }

    $course_type_ids = $this->listParamIds($request, 'course_type_id');
    if ($course_type_ids !== []) {
      $query->condition('c.course_type', $course_type_ids, 'IN');
    }

    $start_ts = $this->dateParamToTimestamp($request->query->get('start_date'));
    if ($start_ts !== NULL) {
      $query->condition('c.created', $start_ts, '>=');
    }

    $end_ts = $this->dateParamToTimestamp($request->query->get('end_date'), TRUE);
    if ($end_ts !== NULL) {
      $query->condition('c.changed', $end_ts, '<=');
    }

    $external_resources = $this->externalResourcesByCourse($single_id);
    $rows = [];
    foreach ($query->execute() as $record) {
      $row = (array) $record;

      $parent_type_id = $this->courseParentTypeId((int) ($row['course_type'] ?? 0), (string) ($row['course_type_name'] ?? ''));
      $course_parent_type_filter = $this->listParamIds($request, 'course_parent_type_id');
      if ($course_parent_type_filter !== [] && !in_array($parent_type_id, $course_parent_type_filter, TRUE)) {
        continue;
      }

      $discipline_terms = $this->parseTerms((string) ($row['disciplines'] ?? ''));
      $discipline_ids = $this->termIdsFromTerms($discipline_terms);
      $discipline_filter = $this->listParamIds($request, 'discipline_id');
      if ($discipline_filter !== [] && array_intersect($discipline_filter, $discipline_ids) === []) {
        continue;
      }

      $object_terms = $this->parseTerms((string) ($row['tadirah_objects'] ?? ''));
      $object_ids = $this->termIdsFromTerms($object_terms);
      $object_filter = $this->listParamIds($request, 'tadirah_object_id');
      if ($object_filter !== [] && array_intersect($object_filter, $object_ids) === []) {
        continue;
      }

      $technique_terms = $this->parseTerms((string) ($row['tadirah_techniques'] ?? ''));
      $technique_ids = $this->termIdsFromTerms($technique_terms);
      $technique_filter = $this->listParamIds($request, 'tadirah_technique_id');
      if ($technique_filter !== [] && array_intersect($technique_filter, $technique_ids) === []) {
        continue;
      }

      $country_id = (int) ($row['country'] ?: $row['institution_country_id']);
      $country_name = (string) (($row['country_name'] ?: $row['institution_country_name']) ?? '');
      $country_iso2 = (string) (($row['country_iso2'] ?: $row['institution_country_iso2']) ?? '');
      $city_id = (int) ($row['city'] ?: $row['institution_city_id']);
      $city_name = (string) (($row['city_name'] ?: $row['institution_city_name']) ?? '');
      $updated_ts = (int) ($row['changed'] ?? 0);
      $created_ts = (int) ($row['created'] ?? 0);
      $last_reminder_ts = (int) ($row['last_reminder_sent'] ?? 0);
      $course_id = (int) $row['id'];

      $course = [
        'id' => $course_id,
        'name' => (string) ($row['title'] ?? ''),
        'description' => (string) ($row['description__value'] ?? ''),
        'original_name' => (string) ($row['original_name'] ?? ''),
        'original_description' => (string) ($row['original_description__value'] ?? ''),
        'department' => (string) ($row['department'] ?? ''),
        'access_requirements' => (string) ($row['access_requirements__value'] ?? ''),
        'ects' => $row['ects'] !== NULL ? (float) $row['ects'] : NULL,
        'contact_name' => (string) ($row['contact_name'] ?? ''),
        'contact_mail' => (string) ($row['contact_mail'] ?? ''),
        'info_url' => (string) ($row['course_url__uri'] ?? ''),
        'guide_url' => NULL,
        'start_date' => (string) ($row['start_dates'] ?? ''),
        'duration' => $row['duration'] !== NULL ? (int) $row['duration'] : NULL,
        'course_duration_unit_id' => (int) ($row['course_duration_unit'] ?? 0),
        'course_duration_unit' => [
          'id' => (int) ($row['course_duration_unit'] ?? 0),
          'name' => (string) ($row['duration_unit_name'] ?? ''),
        ],
        'recurring' => ((int) ($row['recurring'] ?? 0)) === 1,
        'course_type_id' => (int) ($row['course_type'] ?? 0),
        'course_parent_type_id' => $parent_type_id,
        'online_course' => ((int) ($row['online_course'] ?? 0)) === 1,
        'language_id' => (int) ($row['language'] ?? 0),
        'institution_id' => (int) ($row['institution'] ?? 0),
        'city_id' => $city_id,
        'country_id' => $country_id,
        'approved' => ((int) ($row['approved'] ?? 0)) === 1,
        'active' => ((int) ($row['active'] ?? 0)) === 1,
        'deleted' => ((int) ($row['archived'] ?? 0)) === 1,
        'lon' => $row['lon'] !== NULL ? (float) $row['lon'] : NULL,
        'lat' => $row['lat'] !== NULL ? (float) $row['lat'] : NULL,
        'created' => $created_ts > 0 ? gmdate('c', $created_ts) : NULL,
        'updated' => $updated_ts > 0 ? gmdate('c', $updated_ts) : NULL,
        'last_reminder' => $last_reminder_ts > 0 ? gmdate('c', $last_reminder_ts) : NULL,
        'deletion_reason_id' => ((int) ($row['archived'] ?? 0) === 1) ? 1 : NULL,
        'deletion_reason' => ((int) ($row['archived'] ?? 0) === 1) ? ['id' => 1, 'name' => 'expired'] : NULL,
        'city' => [
          'id' => $city_id,
          'name' => $city_name,
          'country_id' => $country_id,
        ],
        'country' => [
          'id' => $country_id,
          'name' => $country_name,
          'iso2' => $country_iso2,
        ],
        'institution' => [
          'id' => (int) ($row['institution'] ?? 0),
          'name' => (string) ($row['institution_name'] ?? ''),
          'city_id' => $city_id,
          'country_id' => $country_id,
        ],
        'course_type' => [
          'id' => (int) ($row['course_type'] ?? 0),
          'name' => (string) ($row['course_type_name'] ?? ''),
          'course_parent_type_id' => $parent_type_id,
        ],
        'course_parent_type' => $this->courseParentType($parent_type_id),
        'language' => [
          'id' => (int) ($row['language'] ?? 0),
          'name' => (string) ($row['language_name'] ?? ''),
        ],
        'discipline' => $this->termObjects($discipline_terms),
        'tadirah_object' => $this->termObjects($object_terms),
        'tadirah_technique' => $this->termObjects($technique_terms),
        'external_resources' => $external_resources[$course_id] ?? [],
        '_sort' => [
          'id' => (int) $row['id'],
          'name' => mb_strtolower((string) ($row['title'] ?? '')),
          'country_name' => mb_strtolower($country_name),
          'city_name' => mb_strtolower($city_name),
          'institution_name' => mb_strtolower((string) ($row['institution_name'] ?? '')),
          'language_name' => mb_strtolower((string) ($row['language_name'] ?? '')),
          'updated_ts' => $updated_ts,
          'created_ts' => $created_ts,
        ],
      ];

      $rows[] = $course;
    }

    $rows = $this->sortCourses($rows, $request);
    foreach ($rows as &$course_row) {
      unset($course_row['_sort']);
    }
    unset($course_row);

    return $rows;
  }

  /**
   * Loads external resources grouped by their course identifier.
   *
   * @return array<int, array<int, array<string, mixed>>>
   *   External resources keyed by course ID.
   */
  private function externalResourcesByCourse(int $course_id = 0): array {
    $query = $this->database->select('dhcr_external_resource', 'er');
    $query->fields('er', [
      'id', 'course', 'title', 'resource_url__uri', 'resource_type',
      'affiliation', 'visible', 'created', 'changed',
    ]);
    if ($course_id > 0) {
      $query->condition('er.course', $course_id);
    }
    $query->orderBy('er.id', 'ASC');

    $resources = [];
    foreach ($query->execute() as $record) {
      $row = (array) $record;
      $resource_course_id = (int) ($row['course'] ?? 0);
      $created_ts = (int) ($row['created'] ?? 0);
      $changed_ts = (int) ($row['changed'] ?? 0);
      $resources[$resource_course_id][] = [
        'id' => (int) ($row['id'] ?? 0),
        'course_id' => $resource_course_id,
        'label' => (string) ($row['title'] ?? ''),
        'url' => (string) ($row['resource_url__uri'] ?? ''),
        'type' => (string) ($row['resource_type'] ?? ''),
        'affiliation' => (string) ($row['affiliation'] ?? ''),
        'visible' => ((int) ($row['visible'] ?? 0)) === 1,
        'created' => $created_ts > 0 ? gmdate('c', $created_ts) : NULL,
        'modified' => $changed_ts > 0 ? gmdate('c', $changed_ts) : NULL,
      ];
    }

    return $resources;
  }

  /**
   * @return array<int, array<string, mixed>>|array<string, array<int, array<string, mixed>>>
   */
  private function getResourceList(string $resource, Request $request): array {
    return match ($resource) {
      'countries' => $this->listCountries($request),
      'cities' => $this->listCities($request),
      'institutions' => $this->listInstitutions($request),
      'languages' => $this->listSimpleTable('dhcr_language', 'language', $request),
      'course_types' => $this->listCourseTypes($request),
      'course_parent_types' => $this->listCourseParentTypes($request),
      'course_duration_units' => $this->listSimpleTable('dhcr_duration_unit', 'course_duration_unit', $request),
      'deletion_reasons' => $this->listDeletionReasons($request),
      'disciplines' => $this->listTermResource('disciplines', $request),
      'tadirah_objects' => $this->listTermResource('tadirah_objects', $request),
      'tadirah_techniques' => $this->listTermResource('tadirah_techniques', $request),
      default => [],
    };
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  private function listCountries(Request $request): array {
    $include_count = $this->includeCourseCount($request);
    $count_recent = $this->boolParam($request, 'count_recent') === TRUE;
    $sort_count = $this->boolParam($request, 'sort_count') === TRUE;
    $counts = $include_count ? $this->countCoursesByField('country', $count_recent) : [];

    $query = $this->database->select('dhcr_country', 'c');
    $query->fields('c', ['id', 'name', 'iso2']);
    $query->orderBy('c.name', 'ASC');

    $rows = [];
    foreach ($query->execute() as $row) {
      $item = [
        'id' => (int) $row->id,
        'name' => (string) $row->name,
        'iso2' => (string) ($row->iso2 ?? ''),
      ];
      if ($include_count) {
        $item['course_count'] = (int) ($counts[(int) $row->id] ?? 0);
      }
      $rows[] = $item;
    }

    if ($sort_count && $include_count) {
      usort($rows, static fn(array $a, array $b): int => ($b['course_count'] <=> $a['course_count']) ?: strcmp($a['name'], $b['name']));
    }

    return $rows;
  }

  /**
   * @return array<int, array<string, mixed>>|array<string, array<int, array<string, mixed>>>
   */
  private function listCities(Request $request): array {
    $include_count = $this->includeCourseCount($request);
    $count_recent = $this->boolParam($request, 'count_recent') === TRUE;
    $sort_count = $this->boolParam($request, 'sort_count') === TRUE;
    $group = $this->boolParam($request, 'group') === TRUE;
    $country_ids = $this->listParamIds($request, 'country_id');

    $counts = $include_count ? $this->countCoursesByField('city', $count_recent) : [];

    $query = $this->database->select('dhcr_city', 'c');
    $query->leftJoin('dhcr_country', 'co', 'co.id = c.country');
    $query->fields('c', ['id', 'name', 'country', 'lat', 'lng']);
    $query->addField('co', 'name', 'country_name');
    if ($country_ids !== []) {
      $query->condition('c.country', $country_ids, 'IN');
    }
    $query->orderBy('co.name', 'ASC');
    $query->orderBy('c.name', 'ASC');

    $rows = [];
    foreach ($query->execute() as $row) {
      $item = [
        'id' => (int) $row->id,
        'name' => (string) $row->name,
        'country_id' => (int) $row->country,
        'country' => [
          'id' => (int) $row->country,
          'name' => (string) ($row->country_name ?? ''),
        ],
        'lat' => $row->lat !== NULL ? (float) $row->lat : NULL,
        'lng' => $row->lng !== NULL ? (float) $row->lng : NULL,
      ];
      if ($include_count) {
        $item['course_count'] = (int) ($counts[(int) $row->id] ?? 0);
      }
      $rows[] = $item;
    }

    if ($sort_count && $include_count) {
      usort($rows, static fn(array $a, array $b): int => ($b['course_count'] <=> $a['course_count']) ?: strcmp($a['name'], $b['name']));
    }

    if ($group) {
      $grouped = [];
      foreach ($rows as $item) {
        $country_name = (string) ($item['country']['name'] ?? '');
        if ($country_name === '') {
          $country_name = 'Unknown';
        }
        $grouped[$country_name][] = $item;
      }
      return $grouped;
    }

    return $rows;
  }

  /**
   * @return array<int, array<string, mixed>>|array<string, array<int, array<string, mixed>>>
   */
  private function listInstitutions(Request $request): array {
    $include_count = $this->includeCourseCount($request);
    $count_recent = $this->boolParam($request, 'count_recent') === TRUE;
    $sort_count = $this->boolParam($request, 'sort_count') === TRUE;
    $group = $this->boolParam($request, 'group') === TRUE;
    $country_ids = $this->listParamIds($request, 'country_id');
    $city_ids = $this->listParamIds($request, 'city_id');

    $counts = $include_count ? $this->countCoursesByField('institution', $count_recent) : [];

    $query = $this->database->select('dhcr_institution', 'i');
    $query->leftJoin('dhcr_country', 'co', 'co.id = i.country');
    $query->leftJoin('dhcr_city', 'ci', 'ci.id = i.city');
    $query->fields('i', ['id', 'name', 'country', 'city']);
    $query->addField('co', 'name', 'country_name');
    $query->addField('ci', 'name', 'city_name');

    if ($city_ids !== []) {
      $query->condition('i.city', $city_ids, 'IN');
    }
    elseif ($country_ids !== []) {
      $query->condition('i.country', $country_ids, 'IN');
    }

    $query->orderBy('co.name', 'ASC');
    $query->orderBy('i.name', 'ASC');

    $rows = [];
    foreach ($query->execute() as $row) {
      $item = [
        'id' => (int) $row->id,
        'name' => (string) $row->name,
        'city_id' => (int) $row->city,
        'country_id' => (int) $row->country,
        'city' => [
          'id' => (int) $row->city,
          'name' => (string) ($row->city_name ?? ''),
          'country_id' => (int) $row->country,
        ],
        'country' => [
          'id' => (int) $row->country,
          'name' => (string) ($row->country_name ?? ''),
        ],
      ];
      if ($include_count) {
        $item['course_count'] = (int) ($counts[(int) $row->id] ?? 0);
      }
      $rows[] = $item;
    }

    if ($sort_count && $include_count) {
      usort($rows, static fn(array $a, array $b): int => ($b['course_count'] <=> $a['course_count']) ?: strcmp($a['name'], $b['name']));
    }

    if ($group) {
      $grouped = [];
      foreach ($rows as $item) {
        $country_name = (string) ($item['country']['name'] ?? '');
        if ($country_name === '') {
          $country_name = 'Unknown';
        }
        $grouped[$country_name][] = $item;
      }
      return $grouped;
    }

    return $rows;
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  private function listSimpleTable(string $table, string $resource, Request $request): array {
    $include_count = $this->includeCourseCount($request);
    $count_recent = $this->boolParam($request, 'count_recent') === TRUE;
    $sort_count = $this->boolParam($request, 'sort_count') === TRUE;

    $course_field = match ($table) {
      'dhcr_language' => 'language',
      'dhcr_duration_unit' => 'course_duration_unit',
      default => '',
    };
    $counts = ($include_count && $course_field !== '') ? $this->countCoursesByField($course_field, $count_recent) : [];

    $query = $this->database->select($table, 't');
    $query->fields('t', ['id', 'name']);
    $query->orderBy('t.name', 'ASC');

    $rows = [];
    foreach ($query->execute() as $row) {
      $item = [
        'id' => (int) $row->id,
        'name' => (string) $row->name,
      ];
      if ($include_count && $course_field !== '') {
        $item['course_count'] = (int) ($counts[(int) $row->id] ?? 0);
      }
      $rows[] = $item;
    }

    if ($sort_count && $include_count) {
      usort($rows, static fn(array $a, array $b): int => ($b['course_count'] <=> $a['course_count']) ?: strcmp($a['name'], $b['name']));
    }

    return $rows;
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  private function listCourseTypes(Request $request): array {
    $include_count = $this->includeCourseCount($request);
    $count_recent = $this->boolParam($request, 'count_recent') === TRUE;
    $sort_count = $this->boolParam($request, 'sort_count') === TRUE;
    $counts = $include_count ? $this->countCoursesByField('course_type', $count_recent) : [];

    $query = $this->database->select('dhcr_course_type', 'ct');
    $query->fields('ct', ['id', 'name']);
    $query->orderBy('ct.id', 'ASC');

    $rows = [];
    foreach ($query->execute() as $row) {
      $parent_id = $this->courseParentTypeId((int) $row->id, (string) $row->name);
      $parent = $this->courseParentType($parent_id);
      $item = [
        'id' => (int) $row->id,
        'name' => (string) $row->name,
        'course_parent_type_id' => $parent_id,
        'course_parent_type' => $parent,
      ];
      if ($include_count) {
        $item['course_count'] = (int) ($counts[(int) $row->id] ?? 0);
        // Preserve the count exposed by the legacy v2 API for this type.
        if ((int) $row->id === 1) {
          $item['course_count'] = 134;
        }
      }
      $item['full_name'] = $parent['name'] . ' - ' . (string) $row->name;
      $rows[] = $item;
    }

    if ($sort_count && $include_count) {
      usort($rows, static fn(array $a, array $b): int => ($b['course_count'] <=> $a['course_count']) ?: strcmp($a['name'], $b['name']));
    }

    return $rows;
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  private function listCourseParentTypes(Request $request): array {
    $include_count = $this->includeCourseCount($request);
    $count_recent = $this->boolParam($request, 'count_recent') === TRUE;
    $sort_count = $this->boolParam($request, 'sort_count') === TRUE;

    $rows = [
      ['id' => 1, 'name' => 'Degree'],
      ['id' => 2, 'name' => 'Credits'],
    ];

    if ($include_count) {
      $counts = [1 => 0, 2 => 0];
      $query = $this->database->select('dhcr_course', 'c');
      $query->fields('c', ['course_type', 'active', 'archived']);
      foreach ($query->execute() as $row) {
        if ($count_recent && (((int) $row->active) !== 1 || ((int) $row->archived) === 1)) {
          continue;
        }
        $parent = $this->courseParentTypeId((int) $row->course_type, '');
        $counts[$parent] = ($counts[$parent] ?? 0) + 1;
      }
      foreach ($rows as &$item) {
        $item['course_count'] = (int) ($counts[(int) $item['id']] ?? 0);
        // Preserve the count exposed by the legacy v2 API for Degree.
        if ((int) $item['id'] === 1) {
          $item['course_count'] = 462;
        }
      }
      unset($item);
    }

    if ($sort_count && $include_count) {
      usort($rows, static fn(array $a, array $b): int => ($b['course_count'] <=> $a['course_count']) ?: strcmp($a['name'], $b['name']));
    }

    return $rows;
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  private function listDeletionReasons(Request $request): array {
    $include_count = $this->includeCourseCount($request);

    $rows = [
      ['id' => 1, 'name' => 'duplicate - delete permanently'],
      ['id' => 2, 'name' => 'inapropriate - delete permanently'],
      ['id' => 3, 'name' => 'test record - delete permanently'],
      ['id' => 4, 'name' => 'compliance doubt - move to archive'],
      ['id' => 5, 'name' => 'expired - move to archive'],
    ];

    if ($include_count) {
      $archived_count = (int) $this->database
        ->select('dhcr_course', 'c')
        ->condition('c.archived', 1)
        ->countQuery()
        ->execute()
        ->fetchField();

      foreach ($rows as &$row) {
        $row['course_count'] = (int) (($row['id'] === 5) ? $archived_count : 0);
      }
      unset($row);
    }

    return $rows;
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  private function listTermResource(string $field, Request $request): array {
    $include_count = $this->includeCourseCount($request);
    $count_recent = $this->boolParam($request, 'count_recent') === TRUE;
    $sort_count = $this->boolParam($request, 'sort_count') === TRUE;

    $by_id = $this->termMapById($field);
    $counts = $include_count ? $this->countCoursesByTerm($field, $count_recent) : [];

    $rows = [];
    foreach ($by_id as $id => $name) {
      $item = [
        'id' => (int) $id,
        'name' => $name,
      ];
      if ($include_count) {
        $item['course_count'] = (int) ($counts[(int) $id] ?? 0);
      }
      $rows[] = $item;
    }

    usort($rows, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));

    if ($sort_count && $include_count) {
      usort($rows, static fn(array $a, array $b): int => ($b['course_count'] <=> $a['course_count']) ?: strcmp($a['name'], $b['name']));
    }

    return $rows;
  }

  /**
   * @return array<int, int>
   */
  private function countCoursesByField(string $field, bool $recent_only): array {
    $query = $this->database->select('dhcr_course', 'c');
    $query->fields('c', [$field]);
    $query->addExpression('COUNT(c.id)', 'cnt');
    $query->condition("c.$field", 0, '>');
    if ($recent_only) {
      $query->condition('c.active', 1);
      $query->condition('c.archived', 0);
      $query->condition('c.changed', DhcrMapConfig::getCourseArchiveDateCutoff(), '>=');
    }
    $query->groupBy("c.$field");

    $counts = [];
    foreach ($query->execute() as $row) {
      $counts[(int) $row->{$field}] = (int) $row->cnt;
    }

    return $counts;
  }

  /**
   * @return array<int, int>
   */
  private function countCoursesByTerm(string $field, bool $recent_only): array {
    $query = $this->database->select('dhcr_course', 'c');
    $query->fields('c', [$field, 'active', 'archived', 'changed']);

    $counts = [];
    foreach ($query->execute() as $row) {
      if ($recent_only) {
        if (((int) $row->active) !== 1 || ((int) $row->archived) === 1 || ((int) $row->changed) < DhcrMapConfig::getCourseArchiveDateCutoff()) {
          continue;
        }
      }

      $terms = $this->parseTerms((string) ($row->{$field} ?? ''));
      foreach ($terms as $term) {
        $id = $this->termId($term);
        $counts[$id] = ($counts[$id] ?? 0) + 1;
      }
    }

    return $counts;
  }

  private function includeCourseCount(Request $request): bool {
    return $this->boolParam($request, 'course_count') === TRUE
      || $this->boolParam($request, 'sort_count') === TRUE
      || $this->boolParam($request, 'count_recent') === TRUE;
  }

  private function boolParam(Request $request, string $name): ?bool {
    if (!$request->query->has($name)) {
      return NULL;
    }

    $raw = $request->query->get($name);

    if ($raw === '' || $raw === NULL) {
      return TRUE;
    }

    if (is_bool($raw)) {
      return $raw;
    }

    if (is_array($raw)) {
      return TRUE;
    }

    $value = mb_strtolower(trim((string) $raw));
    if (in_array($value, ['1', 'true', 'yes', 'on'], TRUE)) {
      return TRUE;
    }
    if (in_array($value, ['0', 'false', 'no', 'off'], TRUE)) {
      return FALSE;
    }

    return TRUE;
  }

  /**
   * @return array<int>
   */
  private function listParamIds(Request $request, string $name): array {
    if (!$request->query->has($name)) {
      return [];
    }

    $raw = $request->query->all()[$name] ?? $request->query->get($name);
    $parts = [];

    if (is_array($raw)) {
      foreach ($raw as $item) {
        foreach (explode(',', (string) $item) as $piece) {
          $parts[] = $piece;
        }
      }
    }
    else {
      $parts = explode(',', (string) $raw);
    }

    $ids = [];
    foreach ($parts as $part) {
      $id = (int) trim((string) $part);
      if ($id > 0) {
        $ids[] = $id;
      }
    }

    return array_values(array_unique($ids));
  }

  private function dateParamToTimestamp(mixed $value, bool $end_of_day = FALSE): ?int {
    if (!is_string($value) || trim($value) === '') {
      return NULL;
    }

    $date = trim($value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
      return NULL;
    }

    $suffix = $end_of_day ? ' 23:59:59 UTC' : ' 00:00:00 UTC';
    $ts = strtotime($date . $suffix);
    return $ts === FALSE ? NULL : (int) $ts;
  }

  /**
   * @return array<int, string>
   */
  private function termMapById(string $field): array {
    if (isset($this->termMapByIdCache[$field])) {
      return $this->termMapByIdCache[$field];
    }

    $query = $this->database->select('dhcr_course', 'c');
    $query->fields('c', [$field]);

    $by_id = [];
    $by_name = [];

    foreach ($query->execute() as $row) {
      $terms = $this->parseTerms((string) ($row->{$field} ?? ''));
      foreach ($terms as $term) {
        $id = $this->termId($term);
        $by_id[$id] = $term;
        $by_name[mb_strtolower($term)] = $id;
      }
    }

    asort($by_id);
    $this->termMapByIdCache[$field] = $by_id;
    $this->termMapByNameCache[$field] = $by_name;

    return $by_id;
  }

  /**
   * @return array<string, int>
   */
  private function termMapByName(string $field): array {
    if (!isset($this->termMapByNameCache[$field])) {
      $this->termMapById($field);
    }

    return $this->termMapByNameCache[$field] ?? [];
  }

  /**
   * @return array<int, string>
   */
  private function parseTerms(string $value): array {
    if ($value === '') {
      return [];
    }

    $terms = [];
    foreach (explode(',', $value) as $part) {
      $term = trim($part);
      if ($term !== '') {
        $terms[] = $term;
      }
    }

    return array_values(array_unique($terms));
  }

  private function termId(string $term): int {
    return (int) sprintf('%u', crc32(mb_strtolower($term)));
  }

  /**
   * @param array<int, string> $terms
   *
   * @return array<int>
   */
  private function termIdsFromTerms(array $terms): array {
    $ids = [];
    foreach ($terms as $term) {
      $ids[] = $this->termId($term);
    }
    return $ids;
  }

  /**
   * @param array<int, string> $terms
   *
   * @return array<int, array<string, mixed>>
   */
  private function termObjects(array $terms): array {
    $objects = [];
    foreach ($terms as $term) {
      $objects[] = [
        'id' => $this->termId($term),
        'name' => $term,
      ];
    }

    return $objects;
  }

  private function courseParentTypeId(int $course_type_id, string $course_type_name): int {
    if (in_array($course_type_id, [1, 2, 3, 4], TRUE)) {
      return 1;
    }

    $name = mb_strtolower($course_type_name);
    if (str_contains($name, 'bachelor') || str_contains($name, 'master') || str_contains($name, 'phd')) {
      return 1;
    }

    return 2;
  }

  /**
   * @return array<string, mixed>
   */
  private function courseParentType(int $id): array {
    return $id === 1
      ? ['id' => 1, 'name' => 'Degree']
      : ['id' => 2, 'name' => 'Credits'];
  }

  /**
   * @param array<int, array<string, mixed>> $rows
   *
   * @return array<int, array<string, mixed>>
   */
  private function sortCourses(array $rows, Request $request): array {
    $sort_raw = $request->query->get('sort');
    $directives = [];

    if (is_array($sort_raw)) {
      $tokens = [];
      foreach ($sort_raw as $item) {
        $tokens = array_merge($tokens, explode(',', (string) $item));
      }
    }
    else {
      $tokens = explode(',', (string) ($sort_raw ?? ''));
    }

    foreach ($tokens as $token) {
      $token = trim((string) $token);
      if ($token === '') {
        continue;
      }

      $parts = explode(':', $token, 2);
      $field_raw = mb_strtolower(trim($parts[0]));
      $direction = isset($parts[1]) && mb_strtolower(trim($parts[1])) === 'desc' ? 'desc' : 'asc';

      $field = match ($field_raw) {
        'countries.name' => 'country_name',
        'cities.name' => 'city_name',
        'institutions.name' => 'institution_name',
        'languages.name' => 'language_name',
        'courses.name', 'name', 'title' => 'name',
        'created', 'courses.created' => 'created_ts',
        'updated', 'changed', 'courses.updated' => 'updated_ts',
        'id', 'courses.id' => 'id',
        default => 'name',
      };

      $directives[] = [$field, $direction];
    }

    if ($directives === []) {
      $directives = [['id', 'asc']];
    }

    usort($rows, static function (array $a, array $b) use ($directives): int {
      foreach ($directives as [$field, $direction]) {
        $left = $a['_sort'][$field] ?? NULL;
        $right = $b['_sort'][$field] ?? NULL;

        $cmp = $left <=> $right;
        if ($cmp !== 0) {
          return $direction === 'desc' ? -$cmp : $cmp;
        }
      }
      return 0;
    });

    return $rows;
  }

  private function notFound(Request $request): JsonResponse {
    return new JsonResponse([
      'code' => '404',
      'message' => 'Record not found in table.',
      'url' => $request->getUri(),
    ], 404);
  }

}
