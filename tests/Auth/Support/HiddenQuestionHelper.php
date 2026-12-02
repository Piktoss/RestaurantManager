<?php

declare(strict_types=1);

namespace App\Tests\Auth\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/** Windows' real hiddeninput.exe reads the console, so test prompts through CommandTester's stream. */
final class HiddenQuestionHelper extends QuestionHelper
{
    public function ask(InputInterface $input, OutputInterface $output, Question $question): mixed
    {
        Assert::assertTrue($question->isHidden());
        Assert::assertFalse($question->isHiddenFallback());
        Assert::assertFalse($question->isTrimmable());
        Assert::assertInstanceOf(StreamableInputInterface::class, $input);
        $line = fgets($input->getStream());
        Assert::assertNotFalse($line);

        return $line;
    }
}
