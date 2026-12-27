<?php

declare(strict_types=1);

namespace Tests\Atom\Form;

use Atom\Model;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ModelFormSettingsTest extends TestCase
{
    public function testReadsWrappersAndFieldProperties(): void
    {
        $model = $this->model([
            'base' => ['outer' => ['type' => 'p', 'attr' => ['class' => 'row', 'id' => 'box', 'data-size' => 5]], 'inner' => ['attr' => []]],
            'title' => ['type' => 'select', 'size' => 3, 'options' => ['a' => 'A']],
        ]);

        self::assertSame('p', $model->getInputOuterType());
        self::assertSame('row', $model->getInputOuterAttribute('class'));
        self::assertSame('5', $model->getInputOuterAttribute('data-size'));
        self::assertFalse($model->getInputOuterAttribute('style'));
        self::assertStringContainsString('id="box"', (string) $model->getInputOuterAttributes());
        self::assertSame('div', $model->getInputInnerType());
        self::assertSame('', $model->getInputInnerAttributes());
        self::assertFalse($model->getInputTargetAttributes());
        self::assertSame(3, $model->getProperty('title', 'size'));
        self::assertFalse($model->getProperty('title', 'options'));
        self::assertSame(['a' => 'A'], $model->getOptionSelects('title'));
    }

    public function testUniqueRuleNeedsADatabaseModel(): void
    {
        $model = $this->model([], ['title' => [[Model::RULE_UNIQUE, 'class' => stdClass::class]]]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("'unique' for \"title\"");

        $model->validate();
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, list<string|array<int|string, mixed>>> $rules
     */
    private function model(array $form, array $rules = []): Model
    {
        return new class ($form, $rules) extends Model {
            public string $title = 'text';

            /**
             * @param array<string, mixed> $formSettings
             * @param array<string, list<string|array<int|string, mixed>>> $ruleSettings
             */
            public function __construct(private readonly array $formSettings, private readonly array $ruleSettings) {}

            public function form(): array
            {
                return $this->formSettings;
            }

            public function rules(): array
            {
                return $this->ruleSettings;
            }
        };
    }
}
