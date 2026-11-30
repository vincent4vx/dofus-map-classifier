<?php

declare(strict_types=1);

namespace MapClassifier\Tests\Sprite\Classification\Service;

use MapClassifier\Sprite\Classification\Model\SpriteCategory;
use MapClassifier\Sprite\Classification\Model\SpriteOrientation;
use MapClassifier\Sprite\Classification\Model\SpriteUsage;
use MapClassifier\Sprite\Classification\Service\SpriteTypePrompt;
use MapClassifier\Sprite\Model\InteractiveObject;
use MapClassifier\Sprite\Model\Layer;
use MapClassifier\Sprite\Model\Orientation;
use MapClassifier\Sprite\Model\SpriteExample;
use MapClassifier\Sprite\Model\LocationUsage;
use MapClassifier\Sprite\Model\SpriteMetadata;
use MapClassifier\Sprite\Model\SpriteProfile;
use MapClassifier\Sprite\Model\SpriteSet;
use MapClassifier\Sprite\Model\UsageCount;
use MapClassifier\Sprite\Model\SpriteSize;
use PHPUnit\Framework\TestCase;

use function array_column;

final class SpriteTypePromptTest extends TestCase
{
    public function testRequestBody(): void
    {
        $body = (new SpriteTypePrompt('luna', 'low'))->requestBody($this->profile(), self::metadata(53.0, 27.5), 'data:image/png;base64,xxx');

        $this->assertSame('luna', $body['model']);
        $this->assertSame(['effort' => 'low'], $body['reasoning']);
        $this->assertSame(SpriteTypePrompt::instructions(), $body['instructions']);
        $this->assertSame(['type' => 'input_image', 'image_url' => 'data:image/png;base64,xxx', 'detail' => 'high'], $body['input'][0]['content'][1]);
        $this->assertSame(SpriteTypePrompt::schema($this->profile()->layer), $body['text']['format']['schema']);
        $this->assertTrue($body['text']['format']['strict']);
        $this->assertCount(2, $body['input'][0]['content'], 'No example map');
        $this->assertStringNotContainsString('magenta', $body['input'][0]['content'][0]['text']);
    }

    public function testRequestBodyWithExample(): void
    {
        $body = (new SpriteTypePrompt('luna'))->requestBody($this->profile(), self::metadata(53.0, 27.5), 'data:image/png;base64,xxx', 'data:image/jpeg;base64,yyy');
        $content = $body['input'][0]['content'];

        $this->assertCount(3, $content);
        $this->assertSame('data:image/png;base64,xxx', $content[1]['image_url'], 'Sprite first');
        $this->assertSame(['type' => 'input_image', 'image_url' => 'data:image/jpeg;base64,yyy', 'detail' => 'high'], $content[2]);
        $this->assertStringEndsWith("\n" . SpriteTypePrompt::EXAMPLE_CONTEXT, $content[0]['text']);
        $this->assertStringContainsString('magenta rectangle', SpriteTypePrompt::instructions());
    }

    public function testContext(): void
    {
        $this->assertSame(<<<'TXT'
            Identify the sprite o345.
            Visible size: 53 x 27.5 game pixels (one map cell is 53 x 27 pixels).
            Mainly used as: layer2 (element standing on the ground, drawn above the floor: trees, walls, buildings, furniture, objects).
            Used 120 times, on 80 maps.
            Biomes of these maps (number of maps): plain (50), forest (30).
            Areas: Amakna (70), #12 (10).
            Sub areas: Village (40).
            Indoor / outdoor maps: outdoor (60).
            Kind of places: wild (40), road (20).
            Map cells where it is placed: 80% blocked (not walkable), 20% walkable.
            TXT, SpriteTypePrompt::context($this->profile(), self::metadata(53.0, 27.5)));
    }

    public function testMovementsDescription(): void
    {
        $this->assertSame('54% walkable, 45% blocked (not walkable)', SpriteTypePrompt::movementsDescription([0 => 0.45118, 1 => 0.004048, 2 => 0.003104, 4 => 0.537199, 5 => 0.003328, 6 => 0.001093, 7 => 0.00005]));
        $this->assertSame('100% blocked (not walkable)', SpriteTypePrompt::movementsDescription([0 => 1.0]));
        $this->assertSame('60% interactive object, 40% walkable', SpriteTypePrompt::movementsDescription([1 => 0.6, 4 => 0.4]));
        $this->assertSame('', SpriteTypePrompt::movementsDescription([]), 'Background only');
    }

    public function testContextInteractiveObject(): void
    {
        $profile = new SpriteProfile(SpriteSet::Objects, 7511, Layer::Layer2, 10, 2, 0, [], [], [], [], [], new InteractiveObject(38, 'Wheat', 1));

        $this->assertStringContainsString(
            "\n" . 'Known interactive object (from the game data): "Wheat", resource harvested by a profession: tree, ore, cereal, plant, fish…. Use this name, and choose the category of what the sprite shows.',
            SpriteTypePrompt::context($profile, self::metadata(25.0, 13.0)),
        );
    }

    public function testContextSlope(): void
    {
        $profile = new SpriteProfile(SpriteSet::Grounds, 69, Layer::Ground, 7, 3, 0, [], [], [], [], [], slope: true);

        $this->assertStringContainsString("\nAlso used on sloped ground cells (relief).", SpriteTypePrompt::context($profile, self::metadata(53.0, 27.0, SpriteSet::Grounds, 15)));
    }

    public function testExampleContext(): void
    {
        $profile = static fn (Orientation $orientation) => new SpriteProfile(SpriteSet::Objects, 1, Layer::Layer2, 1, 1, 0, [], [], [], [], [], example: new SpriteExample(10, 20, $orientation));

        $this->assertSame(SpriteTypePrompt::EXAMPLE_CONTEXT, SpriteTypePrompt::exampleContext($profile(new Orientation())));
        $this->assertSame(SpriteTypePrompt::EXAMPLE_CONTEXT, SpriteTypePrompt::exampleContext($profile(new Orientation(0, true))), 'Flipped: the example map is mirrored');
        $this->assertSame(
            SpriteTypePrompt::EXAMPLE_CONTEXT . ' On this map, the sprite is drawn rotated by 2 quarter turns, unlike on the first image: give the orientation of the first image.',
            SpriteTypePrompt::exampleContext($profile(new Orientation(2, true))),
        );
        $this->assertStringEndsWith('rotated by 1 quarter turn, unlike on the first image: give the orientation of the first image.', SpriteTypePrompt::exampleContext($profile(new Orientation(1))));

        $background = new SpriteProfile(SpriteSet::Grounds, 113, Layer::Background, 81, 81, 0, [], [], [], [], [], example: new SpriteExample(9108, 94));
        $this->assertSame(SpriteTypePrompt::BACKGROUND_EXAMPLE_CONTEXT, SpriteTypePrompt::exampleContext($background), 'A background shows through the cells without ground');
    }

    public function testContextGroundShare(): void
    {
        $profile = new SpriteProfile(SpriteSet::Grounds, 69, Layer::Ground, 7, 3, 0, [], [], [], [], [], groundShare: 0.4235);
        $context = SpriteTypePrompt::context($profile, self::metadata(53.0, 27.0, SpriteSet::Grounds));

        $this->assertStringContainsString("\nCovers on average 42.4% of the ground cells of the maps using it.", $context);
        $this->assertStringNotContainsString('ground cells of the maps', SpriteTypePrompt::context($this->profile(), self::metadata(53.0, 27.0)));
    }

    public function testContextMinimalAndTeleportMarker(): void
    {
        $profile = new SpriteProfile(SpriteSet::Objects, 1030, Layer::Layer1, 10, 2, 0, [], [], [], [], []);

        $this->assertSame(<<<'TXT'
            Identify the sprite o1030.
            Visible size: 25 x 13 game pixels (one map cell is 53 x 27 pixels).
            Mainly used as: layer1 (element drawn flat on the ground, below characters: paths, carpets, shadows, small vegetation, ground details).
            Used 10 times, on 2 maps.
            Known sprite: this is the teleport cell marker (cell used to change map), category "marker".
            TXT, SpriteTypePrompt::context($profile, self::metadata(25.0, 13.0)));

        $ground = new SpriteProfile(SpriteSet::Grounds, 1030, Layer::Ground, 10, 2, 0, [], [], [], [], []);
        $this->assertStringNotContainsString('teleport', SpriteTypePrompt::context($ground, self::metadata(1.0, 1.0)));
        $this->assertStringStartsWith('Identify the sprite g1030.', SpriteTypePrompt::context($ground, self::metadata(1.0, 1.0)));
    }

    public function testSchemaAndInstructions(): void
    {
        $schema = SpriteTypePrompt::schema();

        $this->assertSame(array_column(SpriteCategory::cases(), 'value'), $schema['properties']['category']['enum']);
        $this->assertSame(array_keys($schema['properties']), $schema['required']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(['type' => 'boolean'], $schema['properties']['transition']);
        $this->assertStringContainsString('- transition: true if the sprite is a transition', SpriteTypePrompt::instructions());
        $this->assertArrayNotHasKey('usage', $schema['properties'], 'No layer: no usage');
        $this->assertSame([...array_column(SpriteOrientation::cases(), 'value'), null], $schema['properties']['orientation']['enum'], 'Nullable');
        $this->assertSame(['string', 'null'], $schema['properties']['orientation']['type']);
        $this->assertStringContainsString('- orientation: the direction the sprite points to', SpriteTypePrompt::instructions());

        foreach (SpriteUsage::cases() as $usage) {
            $this->assertStringContainsString('    - ' . $usage->value . ': ' . $usage->description(), SpriteTypePrompt::instructions());
        }
    }

    public function testSchemaUsage(): void
    {
        $this->assertSame(['fill', 'variation'], SpriteTypePrompt::schema(Layer::Ground)['properties']['usage']['enum']);
        $this->assertSame(['ground', 'small_object', 'shadow'], SpriteTypePrompt::schema(Layer::Layer1)['properties']['usage']['enum']);
        $this->assertSame(['big_object', 'wall', 'building', 'decoration'], SpriteTypePrompt::schema(Layer::Layer2)['properties']['usage']['enum']);
        $this->assertContains('usage', SpriteTypePrompt::schema(Layer::Layer2)['required']);

        $this->assertArrayNotHasKey('usage', SpriteTypePrompt::schema(Layer::Background)['properties']);
        $this->assertNotContains('usage', SpriteTypePrompt::schema(Layer::Background)['required']);

        foreach (SpriteCategory::cases() as $category) {
            $this->assertStringContainsString('- ' . $category->value . ': ' . $category->description(), SpriteTypePrompt::instructions());
        }
    }

    private function profile(): SpriteProfile
    {
        return new SpriteProfile(
            set: SpriteSet::Objects,
            id: 345,
            layer: Layer::Layer2,
            occurrences: 120,
            maps: 80,
            classifiedMaps: 60,
            areas: [new LocationUsage(0, 'Amakna', 70), new LocationUsage(12, null, 10)],
            subAreas: [new LocationUsage(1, 'Village', 40)],
            biomes: ['plain' => new UsageCount(50, 150), 'forest' => new UsageCount(30, 40)],
            indoor: ['outdoor' => new UsageCount(60, 100)],
            locationTypes: ['wild' => new UsageCount(40, 70), 'road' => new UsageCount(20, 30)],
            movements: [0 => 0.8, 4 => 0.15, 7 => 0.05],
        );
    }

    private static function metadata(float $width, float $height, SpriteSet $set = SpriteSet::Objects, int $frames = 1): SpriteMetadata
    {
        return new SpriteMetadata($set, 1, new SpriteSize($width, $height), $frames, $set->value . '/1.png');
    }
}
