<?php

declare(strict_types=1);

namespace Wexample\SymfonySubscription\Tests\Unit;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;
use Wexample\SymfonyHelpers\Entity\Interfaces\UserEntityInterface;
use Wexample\SymfonySubscription\Entity\Subscription;
use Wexample\SymfonySubscription\Enum\SubscriptionRefusalCause;
use Wexample\SymfonySubscription\Enum\SubscriptionSecurityEventType;
use Wexample\SymfonySubscription\Event\SubscriptionSecurityEvent;
use Wexample\SymfonySubscription\Exception\SubscriptionRefusedException;
use Wexample\SymfonySubscription\Interface\ConsumptionMeterInterface;
use Wexample\SymfonySubscription\Repository\SubscriptionRepository;
use Wexample\SymfonySubscription\Service\SubscriptionPlanRegistry;
use Wexample\SymfonySubscription\Service\SubscriptionService;

/**
 * What an account may still consume, and when it is refused: its running
 * subscription's allowance less what the meter says, never below nothing.
 */
class SubscriptionServiceTest extends TestCase
{
    /** @var list<object> */
    private array $dispatched = [];

    public function testAnUnlimitedPlanHasNoRemainder(): void
    {
        $this->assertNull($this->service()->getRemaining($this->subscription('unlimited')));
    }

    public function testALimitedPlanIsItsAllowanceLessWhatWasConsumed(): void
    {
        $this->assertSame(7, $this->service(consumed: 3)->getRemaining($this->subscription('limited')));
        $this->assertSame(0, $this->service(consumed: 10)->getRemaining($this->subscription('limited')));
        // Consumed past the allowance: nothing left, not a debt.
        $this->assertSame(0, $this->service(consumed: 25)->getRemaining($this->subscription('limited')));
    }

    public function testALimitedPlanNeedsAMeter(): void
    {
        $this->expectException(LogicException::class);

        $this->service(meter: false)->getRemaining($this->subscription('limited'));
    }

    public function testCheckLetsThroughWhatIsLeft(): void
    {
        $user = $this->user();

        $this->service($this->subscription('limited', $user), consumed: 9)->check($user);
        $this->service($this->subscription('unlimited', $user), meter: false)->check($user);

        $this->assertSame([], $this->dispatched);
    }

    public function testCheckRefusesWithoutASubscription(): void
    {
        $this->assertRefused($this->service(null), SubscriptionRefusalCause::NO_SUBSCRIPTION, null);
    }

    public function testCheckRefusesOnceSpent(): void
    {
        $user = $this->user();

        $this->assertRefused($this->service($this->subscription('limited', $user), consumed: 10), SubscriptionRefusalCause::CREDIT_SPENT, 'limited', $user);
    }

    private function assertRefused(
        SubscriptionService $service,
        SubscriptionRefusalCause $cause,
        ?string $plan,
        ?UserEntityInterface $user = null,
    ): void {
        try {
            $service->check($user ?? $this->user());
            $this->fail('The account should have been refused.');
        } catch (SubscriptionRefusedException $exception) {
            $this->assertSame($cause, $exception->refusalCause);
            $this->assertSame(402, $exception->getStatusCode());
        }

        // The refusal is recorded, with why and on which plan.
        $this->assertCount(1, $this->dispatched);
        $event = $this->dispatched[0];
        $this->assertInstanceOf(SubscriptionSecurityEvent::class, $event);
        $this->assertSame(SubscriptionSecurityEventType::REFUSED, $event->type);
        $this->assertSame($cause->value, $event->cause);
        $this->assertSame($plan, $event->extra['plan']);
    }

    private function service(
        ?Subscription $running = null,
        int $consumed = 0,
        bool $meter = true,
    ): SubscriptionService {
        $repository = $this->createStub(SubscriptionRepository::class);
        $repository->method('findRunning')->willReturn($running);

        $dispatcher = $this->createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            $this->dispatched[] = $event;

            return $event;
        });

        $measure = null;
        if ($meter) {
            $measure = $this->createStub(ConsumptionMeterInterface::class);
            $measure->method('measure')->willReturn($consumed);
        }

        return new SubscriptionService(
            $repository,
            new SubscriptionPlanRegistry([
                'limited' => ['allowance' => 10],
                'unlimited' => ['allowance' => null],
            ]),
            $this->createStub(EntityManagerInterface::class),
            $dispatcher,
            new RequestStack(),
            $measure,
        );
    }

    private function subscription(
        string $plan,
        ?UserEntityInterface $user = null,
    ): Subscription {
        return new Subscription($user ?? $this->user(), $plan, new DateTimeImmutable('-1 day'));
    }

    private function user(): UserEntityInterface
    {
        $user = $this->createStub(UserEntityInterface::class);
        $user->method('getId')->willReturn(Uuid::v7());

        return $user;
    }
}
