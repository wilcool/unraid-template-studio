<?php
declare(strict_types=1);

use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Service\ComposeImporter;

TsTest::section('compose importer');
$compose = <<<'YAML'
services:
  app:
    image: example/app:latest
    ports:
      - "8080:8080"
    depends_on:
      - database
    environment:
      - DB_HOST=database
  database:
    image: postgres:16
    volumes:
      - db_data:/var/lib/postgresql/data
volumes:
  db_data:
YAML;
$importer = new ComposeImporter(new TemplateParser(), new TemplateValidator());
$preview = $importer->preview($compose, 'my-photo');
TsTest::eq('each service becomes a separate template', 2, count($preview['services']));
TsTest::eq('service filename uses common prefix', 'my-my-photo-app.xml', $preview['services'][0]['filename']);
TsTest::ok('image maps to repository', str_contains($preview['services'][0]['xml'], '<Repository>example/app:latest</Repository>'));
TsTest::ok('port maps to host and container values', str_contains($preview['services'][0]['xml'], 'Target="8080"')
    && str_contains($preview['services'][0]['xml'], 'Default="8080"'), $preview['services'][0]['xml']);
TsTest::ok('dependency warning is explicit', (bool)array_filter($preview['services'][0]['warnings'], static fn(array $w): bool => str_contains($w['message'], 'depends_on')));
TsTest::ok('named volume warning is explicit', (bool)array_filter($preview['services'][1]['warnings'], static fn(array $w): bool => str_contains($w['message'], 'named Compose volume')));
TsTest::ok('templates pass compatibility validation', $preview['services'][0]['canCreate'] && $preview['services'][1]['canCreate']);

$unsupported = $importer->preview("services:\n  app:\n    image: example/app\n    deploy:\n      replicas: 3\n", 'sample');
TsTest::ok('unsupported nested feature warned and service remains convertible', $unsupported['services'][0]['canCreate'] && (bool)array_filter($unsupported['services'][0]['warnings'], static fn(array $w): bool => str_contains($w['message'], 'deploy')));
$missingImage = $importer->preview("services:\n  app:\n    restart: always\n", 'sample');
TsTest::ok('service without image cannot be created', !$missingImage['services'][0]['canCreate'] && $missingImage['services'][0]['errors'] !== []);
$flow = $importer->preview("services: {app: {image: example/app}}\n", 'sample');
TsTest::ok('unsupported flow YAML rejected', $flow['errors'] !== []);
$unsafe = $importer->preview("services:\n  app:\n    image: 'x</Repository><Injected>yes</Injected>'\n", 'sample');
TsTest::ok('XML special characters are escaped', str_contains($unsafe['services'][0]['xml'], '&lt;/Repository&gt;'));

// Interpolation is the one Compose feature that cannot be resolved offline:
// .env files and the host shell are not read, so "$" expressions are carried
// through literally and the user is told. Guessing a value would silently
// change what the container runs.
$interpolated = $importer->preview(
    "services:\n  app:\n    image: \"\${REGISTRY}/app:latest\"\n    environment:\n      - API_URL=https://\${HOST}:8080/v1\n",
    'sample'
);
$codes = array_column($interpolated['services'][0]['warnings'], 'code');
TsTest::eq('image interpolation is reported twice (image and env value)', 2, count(array_keys($codes, 'interpolation-not-resolved', true)));
TsTest::ok('an interpolated image is kept literal, not guessed', str_contains($interpolated['services'][0]['xml'], '${REGISTRY}/app:latest'));
TsTest::ok('an interpolated env value stays literal', str_contains($interpolated['services'][0]['xml'], 'https://${HOST}:8080/v1'));
TsTest::ok('a template with unresolved interpolation is still convertible', $interpolated['services'][0]['canCreate']);

