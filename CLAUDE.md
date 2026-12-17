# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Money Sprouts is a full-stack application teaching children financial literacy. It has a Symfony 6.3 PHP backend with API Platform generating REST APIs, and an Angular 19 standalone components frontend.

## Local Development
```bash
docker-compose up -d --build    # Start services
npm run dev                      # In separate terminal for frontend
```
- App: http://localhost:8101
- phpMyAdmin: http://localhost:8102

## Code Standards

### Angular/TypeScript
- Standalone components only (no NgModules)
- Max 4 parameters per function
- Max 50 lines per function
- Max 120 character line length
- Nesting max 2 levels deep

### PHP
- Strict typing required

## Key Patterns

- API Platform auto-generates REST endpoints from entities
- ngx-translate handles i18n (EN/DE) - translations in `/translations/`
- Parent approval workflow for child transactions
- Family account system with single login for multiple children
