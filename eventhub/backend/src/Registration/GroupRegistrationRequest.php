<?php

declare(strict_types=1);

namespace App\Registration;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[Exclude]
final readonly class GroupRegistrationRequest
{
    public function __construct(
        #[Assert\Count(min: 1, max: 4)]
        #[Assert\All([new Assert\Sequentially([
            new Assert\NotNull(),
            new Assert\Type('string'),
            new Assert\NotBlank(normalizer: 'trim'),
            new Assert\Length(max: 254, normalizer: 'trim'),
            new Assert\Email(mode: Assert\Email::VALIDATION_MODE_HTML5, normalizer: 'trim'),
        ])])]
        public array $emails,
    ) {
    }

    #[Assert\Callback]
    public function validateList(ExecutionContextInterface $context): void
    {
        if (!array_is_list($this->emails)) {
            $context->buildViolation('Provide an ordered list of email addresses.')->atPath('emails')->addViolation();
        }
    }
}
