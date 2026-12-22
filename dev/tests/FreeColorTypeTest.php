<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests;

use App\Validator\Constraints\HexColor;
use KimaiPlugin\FarbfaecherBundle\Form\FreeColorType;
use KimaiPlugin\FarbfaecherBundle\Service\GraphBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FreeColorTypeTest extends TestCase
{
    #[DataProvider('inputs')]
    public function testNormalizesInput(string $input, ?string $expected): void
    {
        $form = $this->field();
        $form->submit($input);

        self::assertSame($expected, $form->getData());
    }

    /**
     * @return iterable<string, array{0: string, 1: ?string}>
     */
    public static function inputs(): iterable
    {
        yield 'long' => [' #AABBCC ', '#aabbcc'];
        yield 'short' => ['#abc', '#aabbcc'];
        yield 'without #' => ['ABC', '#aabbcc'];
        yield 'empty' => ['  ', null];
        yield 'invalid' => ['Blue', '#blue'];
    }

    public function testInvalidValueIsRejectedByKimai(): void
    {
        $form = $this->field();
        $form->submit('blue');

        $violations = Validation::createValidator()->validate($form->getData(), new HexColor());

        self::assertCount(1, $violations);
    }

    public function testScriptGetsNoColorFromServer(): void
    {
        $attributes = $this->field()->createView()->vars['attr'];

        self::assertSame(GraphBuilder::NO_COLOR, $attributes['data-farbfaecher-no-color']);
    }

    public function testScriptGetsLevelsFromServer(): void
    {
        $attributes = $this->field()->createView()->vars['attr'];

        $levels = json_decode($attributes['data-farbfaecher-levels'], true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(['critical', 'warning', 'info'], array_keys($levels));
        self::assertSame([3, 2, 1], array_column($levels, 'tier'));
        self::assertSame(['red', 'orange', 'yellow'], array_column($levels, 'color'));
    }

    private function field(): FormInterface
    {
        $type = new FreeColorType($this->createStub(TranslatorInterface::class));

        return Forms::createFormFactoryBuilder()->addType($type)->getFormFactory()->create(FreeColorType::class);
    }
}
