<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\DesignSystem\Infrastructure\Form;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Platform\ApiClient\Problem\Problem;
use GardenManager\Web\DesignSystem\Infrastructure\Form\ApiFormSubmission;
use GardenManager\Web\DesignSystem\Infrastructure\Form\ApiViolationMapper;
use GardenManager\Web\Error\Application\Query\ApiFailures;
use GardenManager\Web\Error\Application\View\ApiFailure;
use GardenManager\Web\Error\Application\View\Presentation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The failures of a submitted form, as an ApiFailures that presents every failure as a toast presents them.
 */
#[CoversClass(ApiFormSubmission::class)]
final class ApiFormSubmissionTest extends TestCase
{
    private const string URL = 'https://api.test/v1/plants';

    public function testARefusedTokenGoesToTheRestartOfTheLoginWhateverPresentationItsTypeHas(): void
    {
        $refusal = ApiProblemException::of('POST', self::URL, new Problem(401, 'unauthenticated', 'Unauthenticated'));

        $this->expectExceptionObject($refusal);

        $this->submission()->accepted(self::form(), self::submitted(), static fn(): never => throw $refusal);
    }

    public function testAFailurePresentedAsAToastIsAnErrorFlashAndTheFormShowsAgain(): void
    {
        $request = self::submitted();
        $form = self::form();
        $conflict = ApiProblemException::of('POST', self::URL, new Problem(409, 'plant-moved', 'Conflict'));

        $accepted = $this->submission()->accepted($form, $request, static fn(): never => throw $conflict);

        self::assertFalse($accepted);
        $session = $request->getSession();
        self::assertInstanceOf(Session::class, $session);
        self::assertEquals(['error' => [self::text()]], $session->getFlashBag()->peekAll());
        self::assertCount(0, $form->getErrors(true));
        self::assertSame('Basil', $form->get('name')->getData());
    }

    private function submission(): ApiFormSubmission
    {
        $translator = new class implements TranslatorInterface {
            /**
             * @param array<mixed> $parameters
             */
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $domain . ':' . $id;
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };

        return new ApiFormSubmission(new ApiViolationMapper($translator), $translator, new class implements ApiFailures {
            public function of(ApiException $failure): ApiFailure
            {
                return new ApiFailure(Presentation::Toast, 500, ApiFormSubmissionTest::text(), true);
            }
        });
    }

    public static function text(): TranslatableMessage
    {
        return new TranslatableMessage('plant.moved', domain: 'garden');
    }

    /**
     * @return FormInterface<mixed>
     */
    private static function form(): FormInterface
    {
        return Forms::createFormFactoryBuilder()
            ->addExtension(new HttpFoundationExtension())
            ->getFormFactory()
            ->createNamedBuilder('plant', FormType::class)
            ->add('name', TextType::class)
            ->getForm();
    }

    private static function submitted(): Request
    {
        $request = Request::create('https://app.test/plants', 'POST', ['plant' => ['name' => 'Basil']]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }
}
