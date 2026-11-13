<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Error;

/**
 * The tool error codes (PLAN-MCP §4.2). They travel as MCP tool execution errors: `isError: true` and
 * `structuredContent.error.code`. Protocol faults (unknown tool, malformed request) are JSON-RPC errors instead.
 */
enum ErrorCode: string
{
    case InvalidInput = 'invalid_input';
    case NotFound = 'not_found';
    case NotRentable = 'not_rentable';
    case NotAvailable = 'not_available';
    case RuleRefused = 'rule_refused';
    case PriceHidden = 'price_hidden';
    case ConfirmationRequired = 'confirmation_required';
    case Conflict = 'conflict';
    case Forbidden = 'forbidden';
    case InsufficientScope = 'insufficient_scope';
    case RateLimited = 'rate_limited';
    case NotReady = 'not_ready';
    case Disabled = 'disabled';
    case NotSupported = 'not_supported';

    public function defaultMessage(): string
    {
        return match ($this) {
            self::InvalidInput => 'The arguments are not valid.',
            self::NotFound => 'Not found.',
            self::NotRentable => 'This product is not a rental.',
            self::NotAvailable => 'Not available for these dates.',
            self::RuleRefused => 'The shop\'s booking rules refuse these dates.',
            self::PriceHidden => 'The shop does not show prices for this product; ask the shop for a quote.',
            self::ConfirmationRequired => 'This change needs a valid confirm_token from its preview.',
            self::Conflict => 'The data changed since the preview; preview the change again.',
            self::Forbidden => 'Not allowed.',
            self::InsufficientScope => 'The connection does not have the scope this tool needs.',
            self::RateLimited => 'Too many calls; wait and try again.',
            self::NotReady => 'The shop has not finished setting up rentals.',
            self::Disabled => 'This tool is switched off in the shop\'s settings.',
            self::NotSupported => 'This shop cannot make that change here; use its admin.',
        };
    }
}
