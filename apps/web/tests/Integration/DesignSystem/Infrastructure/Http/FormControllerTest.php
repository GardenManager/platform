<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\DesignSystem\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Problem\ConstraintCode;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\DesignSystem\Infrastructure\Demo\DemoApi;
use GardenManager\Web\DesignSystem\Infrastructure\Form\ApiFormSubmission;
use GardenManager\Web\DesignSystem\Infrastructure\Form\ApiViolationMapper;
use GardenManager\Web\DesignSystem\Infrastructure\Form\TransformationFailureMessages;
use GardenManager\Web\DesignSystem\Infrastructure\Form\TranslatableTexts;
use GardenManager\Web\DesignSystem\Infrastructure\Http\FormController;
use GardenManager\Web\Tests\Fixture\RecordingDemoApi;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The plant form of the component demo, submitted to the demo list API through the form theme of web.
 */
#[CoversClass(FormController::class)]
#[CoversClass(ApiFormSubmission::class)]
#[CoversClass(ApiViolationMapper::class)]
#[CoversClass(TranslatableTexts::class)]
#[CoversClass(TransformationFailureMessages::class)]
final class FormControllerTest extends WebTestCase
{
    private const string APP = 'https://app.gm.localtest.me';
    private const string PAGE = self::APP . '/_components/form';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->setServerParameter('HTTP_ORIGIN', self::APP);
        RecordingDemoApi::start();
        CapturedLog::clear();
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testEveryFieldHasItsLabelHelpAndControlOfTheKit(): void
    {
        $page = $this->browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        $form = $page->filter('form[data-test="plant-form"]');
        self::assertSame('Name*', $form->filter('label[for="plant_name"]')->text());
        self::assertSame('Notes', $form->filter('label[for="plant_notes"]')->text());
        self::assertSame('The name the plant is known by in this garden.', $form->filter('#plant_name_help[data-slot="field-description"]')->text());
        $name = $form->filter('input#plant_name[data-slot="input"]');
        self::assertSame('plant[name]', $name->attr('name'));
        self::assertSame('Tomato', $name->attr('placeholder'));
        self::assertSame('60', $name->attr('maxlength'));
        self::assertNotNull($name->attr('required'));
        self::assertSame('plant_name_help', $name->attr('aria-describedby'));
        self::assertNull($name->attr('aria-invalid'));
        self::assertCount(1, $form->filter('textarea#plant_notes[data-slot="textarea"]'));
        self::assertSame(
            [['', 'Choose a zone'], ['1', 'Zone 1'], ['2', 'Zone 2'], ['3', 'Zone 3']],
            $form->filter('select#plant_zone[data-slot="native-select"] option')->each(static fn(Crawler $option): array => [(string) $option->attr('value'), $option->text()]),
        );
        self::assertSame('date', $form->filter('input#plant_plantedOn')->attr('type'));
        self::assertCount(1, $form->filter('[data-slot="field"][data-orientation="horizontal"] input#plant_perennial[type="checkbox"]'));
        self::assertSame('csrf-token', $form->filter('input[name="plant[_token]"]')->attr('value'));
        self::assertCount(0, $form->filter('[data-slot="field-error"], [data-test="form-errors"]'));
    }

    public function testA422ShowsEachViolationAtItsFieldAndKeepsTheEnteredValues(): void
    {
        RecordingDemoApi::answer('POST', '/v1/plants', RecordingDemoApi::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => [
            ['propertyPath' => 'name', 'code' => ConstraintCode::TooLong->value, 'message' => 'This value is too long. It should have 40 characters or less.'],
            ['propertyPath' => 'plantedOn', 'code' => ConstraintCode::NotLessThanOrEqual->value, 'message' => 'This value should be less than or equal to today.'],
            ['propertyPath' => 'notes', 'code' => 'b9f3e2a1-0c4d-4e5f-8a6b-7c8d9e0f1a2b', 'message' => 'Notes may not mention another garden.'],
        ]]));

        $page = $this->submit([
            'plant[name]' => 'Purple Cherokee heirloom tomato from the greenhouse',
            'plant[notes]' => 'From the garden next door.',
            'plant[zone]' => '1',
            'plant[plantedOn]' => '2027-05-01',
            'plant[perennial]' => true,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('This value is too long.', $page->filter('#plant_name_error[data-slot="field-error"]')->text());
        self::assertSame('This value is too high.', $page->filter('#plant_plantedOn_error')->text());
        self::assertSame('Notes may not mention another garden.', $page->filter('#plant_notes_error')->text());
        $name = $page->filter('input#plant_name');
        self::assertSame('Purple Cherokee heirloom tomato from the greenhouse', $name->attr('value'));
        self::assertSame('true', $name->attr('aria-invalid'));
        self::assertSame('plant_name_help plant_name_error', $name->attr('aria-describedby'));
        self::assertSame('true', $page->filter('[data-slot="field"]:has(> input#plant_name)')->attr('data-invalid'));
        self::assertSame('From the garden next door.', $page->filter('textarea#plant_notes')->text());
        self::assertSame('1', $page->filter('select#plant_zone option[selected]')->attr('value'));
        self::assertSame('2027-05-01', $page->filter('input#plant_plantedOn')->attr('value'));
        self::assertNotNull($page->filter('input#plant_perennial')->attr('checked'));
        self::assertCount(0, $page->filter('[data-test="form-errors"]'));

        self::assertSame(
            [['name' => 'Purple Cherokee heirloom tomato from the greenhouse', 'notes' => 'From the garden next door.', 'zone' => '1', 'plantedOn' => '2027-05-01', 'perennial' => true]],
            self::sentPlants(),
        );
    }

    public function testAViolationThatNamesNoFieldIsAnErrorOfTheForm(): void
    {
        RecordingDemoApi::answer('POST', '/v1/plants', RecordingDemoApi::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => [
            ['propertyPath' => 'wateringSchedule', 'code' => null, 'message' => 'Zone 3 has no winter watering for perennial plants.'],
            ['propertyPath' => '', 'code' => ConstraintCode::IsNull->value, 'message' => 'This value should not be null.'],
        ]]));

        $page = $this->submit(['plant[name]' => 'Rosemary', 'plant[zone]' => '2', 'plant[perennial]' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $errors = $page->filter('form [data-test="form-errors"][role="alert"]');
        self::assertSame('The form could not be saved', $errors->filter('[data-slot="alert-title"]')->text());
        self::assertSame(
            ['Zone 3 has no winter watering for perennial plants.', 'This field is required.'],
            $errors->filter('li')->each(static fn(Crawler $error): string => $error->text()),
        );
        self::assertCount(0, $page->filter('[data-slot="field-error"]'));
        self::assertSame('Rosemary', $page->filter('input#plant_name')->attr('value'));
    }

    public function testA422WithoutViolationsIsAnErrorOfTheFormWithItsDetail(): void
    {
        RecordingDemoApi::answer(
            'POST',
            '/v1/plants',
            RecordingDemoApi::problem(422, ['type' => 'garden-full', 'title' => 'Garden full', 'status' => 422, 'detail' => 'This garden has no room for another plant.']),
            RecordingDemoApi::problem(422, ['type' => 'about:blank', 'title' => 'Unprocessable Content', 'status' => 422]),
        );

        foreach (['This garden has no room for another plant.', 'The service refused these values.'] as $message) {
            $page = $this->submit(['plant[name]' => 'Rosemary', 'plant[zone]' => '1']);

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertSame($message, $page->filter('[data-test="form-errors"] [data-slot="alert-description"]')->text());
            self::assertSame('Rosemary', $page->filter('input#plant_name')->attr('value'));
        }
    }

    public function testA422WithoutViolationsOfARegisteredTypeShowsTheTextOfItsModule(): void
    {
        RecordingDemoApi::answer('POST', '/v1/plants', RecordingDemoApi::problem(422, ['type' => DemoApi::BED_RESTING, 'title' => 'Bed resting', 'status' => 422, 'detail' => 'Bed 3 rests until spring.']));

        $page = $this->submit(['plant[name]' => 'Rosemary', 'plant[zone]' => '3']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('This bed rests this season. Choose another one.', $page->filter('[data-test="form-errors"] [data-slot="alert-description"]')->text());
        self::assertCount(0, $page->filter('[data-slot="toast-viewport"] [data-slot="toast"]'));
    }

    /**
     * @return iterable<string, array{MockResponse, string}>
     */
    public static function conflicts(): iterable
    {
        yield 'a conflict of an unknown type' => [RecordingDemoApi::problem(409, ['type' => 'plant-moved', 'title' => 'Conflict', 'status' => 409, 'detail' => 'Moved to bed 2.']), 'This could not be done. Please try again.'];
        yield 'a conflict of a registered type' => [RecordingDemoApi::problem(409, ['type' => DemoApi::BED_RESTING, 'title' => 'Conflict', 'status' => 409]), 'This bed rests this season. Choose another one.'];
        yield 'another 4xx' => [RecordingDemoApi::problem(429, ['type' => 'too-many-requests', 'title' => 'Too Many Requests', 'status' => 429]), 'This could not be done. Please try again.'];
    }

    #[DataProvider('conflicts')]
    public function testAConflictIsAnErrorToastOverTheFormWithTheEnteredValues(MockResponse $conflict, string $message): void
    {
        RecordingDemoApi::answer('POST', '/v1/plants', $conflict);

        $page = $this->submit(['plant[name]' => 'Rosemary', 'plant[notes]' => 'By the gate.', 'plant[zone]' => '2', 'plant[plantedOn]' => '2026-04-01', 'plant[perennial]' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $toasts = $page->filter('#shell-toaster [data-slot="toast-viewport"] [data-slot="toast"]');
        self::assertSame([['error', $message]], $toasts->each(static fn(Crawler $toast): array => [(string) $toast->attr('data-type'), $toast->filter('[data-slot="toast-title"]')->text()]));
        self::assertSame('Rosemary', $page->filter('input#plant_name')->attr('value'));
        self::assertSame('By the gate.', $page->filter('textarea#plant_notes')->text());
        self::assertSame('2', $page->filter('select#plant_zone option[selected]')->attr('value'));
        self::assertSame('2026-04-01', $page->filter('input#plant_plantedOn')->attr('value'));
        self::assertNotNull($page->filter('input#plant_perennial')->attr('checked'));
        self::assertCount(0, $page->filter('[data-test="form-errors"], [data-slot="field-error"]'));
        self::assertCount(1, self::sentPlants());
    }

    public function testTheDemoApiRefusesTheNamesBusyAndRestingWithAConflict(): void
    {
        foreach (['Busy' => 'This could not be done. Please try again.', 'resting' => 'This bed rests this season. Choose another one.'] as $name => $message) {
            $page = $this->submit(['plant[name]' => $name, 'plant[zone]' => '1']);

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertSame([$message], $page->filter('[data-slot="toast-viewport"] [data-slot="toast"] [data-slot="toast-title"]')->each(static fn(Crawler $title): string => $title->text()));
            self::assertSame($name, $page->filter('input#plant_name')->attr('value'));
        }
    }

    /**
     * @return iterable<string, array{MockResponse, int, string}>
     */
    public static function failuresShownAsAPage(): iterable
    {
        yield '403' => [RecordingDemoApi::problem(403, ['type' => 'forbidden', 'title' => 'Forbidden', 'status' => 403]), Response::HTTP_FORBIDDEN, 'Access denied'];
        yield '404' => [RecordingDemoApi::problem(404, ['type' => 'not-found', 'title' => 'Not Found', 'status' => 404]), Response::HTTP_NOT_FOUND, 'Not found'];
        yield '500' => [RecordingDemoApi::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500]), Response::HTTP_BAD_GATEWAY, 'Something went wrong'];
    }

    #[DataProvider('failuresShownAsAPage')]
    public function testAFailureShownAsAPageTakesThePlaceOfTheFormWithItsStatus(MockResponse $failure, int $status, string $title): void
    {
        RecordingDemoApi::answer('POST', '/v1/plants', $failure);

        $page = $this->submit(['plant[name]' => 'Rosemary', 'plant[zone]' => '1']);

        self::assertResponseStatusCodeSame($status);
        self::assertSame($title, $page->filter('[data-test="error-page"] [data-test="error-title"]')->text());
        self::assertSame((string) $status, $page->filter('[data-test="error-page"]')->attr('data-status'));
        self::assertCount(0, $page->filter('form[data-test="plant-form"]'));
    }

    public function testAnAcceptedPlantRedirectsToTheFormWithAToast(): void
    {
        $this->submit(['plant[name]' => 'Rosemary', 'plant[zone]' => '1', 'plant[plantedOn]' => '2026-04-01']);

        self::assertResponseRedirects('/_components/form', Response::HTTP_SEE_OTHER);
        $page = $this->browser->followRedirect();
        self::assertSame(['Plant added'], $page->filter('[data-slot="toast-viewport"] [data-slot="toast-title"]')->each(static fn(Crawler $title): string => $title->text()));
        self::assertSame([['name' => 'Rosemary', 'notes' => null, 'zone' => '1', 'plantedOn' => '2026-04-01', 'perennial' => false]], self::sentPlants());
    }

    public function testTheDemoApiRefusesAKnownNameWithItsOwnMessage(): void
    {
        $page = $this->submit(['plant[name]' => 'basil', 'plant[zone]' => '1']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('A plant with this name already grows in this garden.', $page->filter('#plant_name_error')->text());
    }

    public function testASubmissionFromAnotherOriginIsRefusedWithoutCallingTheApi(): void
    {
        $form = $this->browser->request('GET', self::PAGE)->filter('form[data-test="plant-form"]')->form(['plant[name]' => 'Rosemary', 'plant[zone]' => '1']);

        foreach ([['HTTP_SEC_FETCH_SITE' => 'cross-site'], ['HTTP_ORIGIN' => 'https://elsewhere.example', 'HTTP_REFERER' => 'https://elsewhere.example/plants']] as $headers) {
            $this->browser->setServerParameters($headers);
            $page = $this->browser->submit($form);

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertSame(
                'The form could not be verified. Reload the page and submit it again.',
                $page->filter('[data-test="form-errors"] [data-slot="alert-description"]')->text(),
            );
            self::assertSame('Rosemary', $page->filter('input#plant_name')->attr('value'));
        }
        self::assertSame([], RecordingDemoApi::requests());
    }

    public function testAValueTheFormCannotReadIsAnErrorOfItsFieldWithoutCallingTheApi(): void
    {
        $page = $this->browser->request('GET', self::PAGE);
        $form = $page->filter('form[data-test="plant-form"]')->form();
        $zone = $form['plant[zone]'];
        self::assertInstanceOf(ChoiceFormField::class, $zone);
        $zone->disableValidation()->select('7');
        $form['plant[name]'] = 'Rosemary';
        $form['plant[plantedOn]'] = 'next spring';
        $page = $this->browser->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('Choose one of the options.', $page->filter('#plant_zone_error')->text());
        self::assertSame('Enter a valid date.', $page->filter('#plant_plantedOn_error')->text());
        self::assertSame([], RecordingDemoApi::requests());
    }

    /**
     * @return list<mixed> the JSON bodies the demo API received
     */
    private static function sentPlants(): array
    {
        return array_map(static fn(array $request): mixed => json_decode($request['body'], true), RecordingDemoApi::requests());
    }

    /**
     * @param array<string, string|bool> $values
     */
    private function submit(array $values): Crawler
    {
        $page = $this->browser->request('GET', self::PAGE);
        $form = $page->filter('form[data-test="plant-form"]')->form();
        foreach ($values as $name => $value) {
            if (true === $value) {
                $field = $form[$name];
                self::assertInstanceOf(ChoiceFormField::class, $field);
                $field->tick();
            } elseif (is_string($value)) {
                $form[$name] = $value;
            }
        }

        return $this->browser->submit($form);
    }
}
