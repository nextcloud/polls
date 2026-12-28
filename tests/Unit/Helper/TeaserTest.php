<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Helper;

use OCA\Polls\Helper\Teaser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TeaserTest extends TestCase {
	/**
	 * @return array<string, array{string, string}>
	 */
	public static function markdown(): array {
		return [
			'empty' => ['', ''],
			'only white space' => [" \n\n ", ''],
			'plain text' => ['Pizza or pasta?', 'Pizza or pasta?'],
			'formatting' => ["# Dinner\n\nWe **eat** _together_, ~~maybe~~ `soon`", 'Dinner We eat together, maybe soon'],
			'line breaks' => ["first  \nsecond\nthird\n\nfourth", 'first second third fourth'],
			'list' => ["- one\n- two\n- [x] three", 'one two three'],
			'table' => ["| a | b |\n|---|---|\n| c | d |", 'a b c d'],
			'link' => ['See [the menu](https://example.com)', 'See the menu'],
			'image' => ['![alt](https://example.com/a.png) Menu', 'Menu'],
			'special characters' => ['Salt & "pepper" < 5 €', 'Salt & "pepper" < 5 €'],
			'html' => ["<script>alert(1)</script>\n\nHello <b>you</b>", 'Hello you'],
		];
	}

	#[DataProvider('markdown')]
	public function testMarkdownIsConvertedToPlainText(string $markdown, string $expected): void {
		$this->assertSame($expected, Teaser::fromMarkdown($markdown));
	}

	public function testLongTextIsShortenedAtTheEndOfAWord(): void {
		$this->assertSame('Größe und…', Teaser::fromMarkdown('Größe und Gewicht', 14));
		$this->assertSame('Größe und Gewicht', Teaser::fromMarkdown('Größe und Gewicht', 17));
	}

	public function testLongTextWithoutSpacesIsShortened(): void {
		$teaser = Teaser::fromMarkdown(str_repeat('ü', 500));

		$this->assertSame(Teaser::MAX_LENGTH, mb_strlen($teaser));
		$this->assertStringEndsWith('ü…', $teaser);
	}
}
