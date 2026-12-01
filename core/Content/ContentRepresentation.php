<?php

declare(strict_types=1);

namespace Core\Content;

/**
 * Representation formats evaluated by ContentAccessPolicy (SEC-03).
 */
enum ContentRepresentation: string
{
    case HTML = 'html';
    case MARKDOWN = 'markdown';
    case FEED = 'feed';
    case SCHEMA = 'schema';
    case API_DETAIL = 'api_detail';
    case API_LIST = 'api_list';
}
