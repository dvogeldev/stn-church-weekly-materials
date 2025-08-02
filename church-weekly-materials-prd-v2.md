## Optimized PRD

# Church Weekly Materials Manager - PRD v2.0

## Executive Summary
WordPress plugin managing church PDF materials (bulletins, liturgical guides, calendars) with automated metadata generation, 45-day cleanup, and GraphQL API for Next.js frontend. Interim solution before SharePoint migration.

## Problem & Solution
**Problem:** Manual PDF uploads, inconsistent metadata, storage bloat, repetitive tasks.

**Solution:** Automated filename parsing → metadata generation → scheduled cleanup → GraphQL API.

## Core Requirements

### File Types & Naming
| Type | Convention | Example | Content Date |
|------|------------|---------|--------------|
| Bulletin | `MMDDYY.pdf` | `072625.pdf` | July 26, 2025 |
| Liturgical | `Liturgical-MMDDYY.pdf` | `Liturgical-072625.pdf` | July 26, 2025 |
| Calendar | `MM-Month-YYYY.pdf` | `07-July-2025.pdf` | July 1, 2025 |

### Data Model
```typescript
interface WeeklyMaterial {
  id: number;
  contentDate: string; // "July 26, 2025"
  uploadDate: string; // ISO 8601
  liturgicalSeason: string;
  bulletinPDF?: string;
  liturgicalGuidePDF?: string;
  monthlyCalendarPDF?: string;
  isCurrentWeek: boolean;
}
```

### GraphQL Schema (Simplified)
```graphql
type WeeklyMaterial {
  id: ID!
  contentDate: String!
  liturgicalSeason: String
  bulletinPDF: String
  liturgicalGuidePDF: String
  monthlyCalendarPDF: String
  isCurrentWeek: Boolean!
}

type Query {
  currentWeekMaterials: WeeklyMaterial
  weeklyMaterials(first: Int, after: String): WeeklyMaterialConnection!
}
```

### Workflow
1. Upload PDFs with naming convention
2. Auto-extract content date, generate metadata
3. Display by content date, delete by upload date (+45 days)
4. Serve via GraphQL to Next.js

## Security & Performance

### Cloudflare Protection
- IP whitelist for `/graphql` (server IP only)
- Rate limiting: 100 req/min
- Block external GraphQL access

### Optimization
- Lazy load PDFs in frontend
- Paginated queries (10 items default)
- Cached GraphQL responses (5 min TTL)

## SharePoint Migration Path
Same data structure → Azure Function → Graph API transition. No frontend changes needed.

---

# Design Document

## Architecture Overview

```mermaid
graph TB
    A[WordPress Admin] -->|Upload PDFs| B[Plugin Processor]
    B --> C[Filename Parser]
    C --> D[Metadata Generator]
    D --> E[Database Storage]
    E --> F[WPGraphQL]
    F --> G[Next.js Frontend]
    G --> H[PDF.js Viewer]
    
    I[Cron Job] -->|45 days| J[Cleanup Process]
    J --> E
```

## Plugin Architecture

### Core Classes
```php
<?php
namespace ChurchWeeklyMaterials;

class Plugin {
    private FileProcessor $fileProcessor;
    private MetadataGenerator $metadataGenerator;
    private CleanupManager $cleanupManager;
    
    public function __construct() {
        $this->fileProcessor = new FileProcessor();
        $this->metadataGenerator = new MetadataGenerator();
        $this->cleanupManager = new CleanupManager();
    }
}

class FileProcessor {
    public function parseFilename(string $filename): ?ParsedFile;
    public function extractContentDate(string $filename): ?DateTime;
    public function determinePDFType(string $filename): PDFType;
}

class MetadataGenerator {
    public function generateCaption(PDFType $type, DateTime $date): string;
    public function generateDescription(PDFType $type, DateTime $date): string;
    public function getLiturgicalSeason(DateTime $date): string;
}
```

### Custom Post Type
```php
// Weekly Materials CPT
register_post_type('weekly_materials', [
    'public' => false,
    'show_in_graphql' => true,
    'graphql_single_name' => 'weeklyMaterial',
    'graphql_plural_name' => 'weeklyMaterials',
    'supports' => ['title', 'custom-fields'],
]);

// ACF Fields
$fields = [
    'content_date' => 'date_picker',
    'upload_date' => 'date_time_picker',
    'bulletin_pdf' => 'file',
    'liturgical_guide_pdf' => 'file',
    'monthly_calendar_pdf' => 'file',
    'liturgical_season' => 'text',
];
```

## Next.js Frontend Architecture

### Component Structure
```
components/
├── pdf/
│   ├── PDFViewer.tsx          # Reusable PDF viewer
│   ├── PDFControls.tsx        # Zoom, download, navigation
│   └── PDFLoader.tsx          # Loading states
├── materials/
│   ├── CurrentWeekView.tsx    # Featured current week
│   ├── ArchiveList.tsx        # Historical materials
│   └── MaterialCard.tsx       # Individual material preview
└── ui/
    └── [shadcn components]
```

### GraphQL Integration
```typescript
// Apollo Client setup
import { ApolloClient, InMemoryCache, createHttpLink } from '@apollo/client';

const httpLink = createHttpLink({
  uri: process.env.NEXT_PUBLIC_GRAPHQL_ENDPOINT,
});

export const client = new ApolloClient({
  link: httpLink,
  cache: new InMemoryCache(),
  defaultOptions: {
    watchQuery: { errorPolicy: 'all' },
    query: { errorPolicy: 'all' }
  }
});

// Custom hooks
export const useCurrentWeekMaterials = () => {
  return useQuery(GET_CURRENT_WEEK_MATERIALS, {
    pollInterval: 300000, // 5 minutes
  });
};
```

### Performance Optimizations
```typescript
// Lazy load PDF.js
const PDFViewer = dynamic(() => import('./PDFViewer'), {
  loading: () => <PDFSkeleton />,
  ssr: false
});

// Image optimization for PDF thumbnails
import Image from 'next/image';

// Virtualized list for archive
import { FixedSizeList as List } from 'react-window';
```

## Database Schema

### Custom Tables
```sql
-- wp_weekly_materials_meta (extends post_meta)
CREATE TABLE wp_weekly_materials_log (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    action VARCHAR(50) NOT NULL,
    details TEXT,
    file_count INT,
    file_size BIGINT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- Indexes for performance
CREATE INDEX idx_content_date ON wp_postmeta (meta_key, meta_value);
CREATE INDEX idx_upload_date ON wp_posts (post_date, post_type);
```

## Security Implementation

### Plugin Security
```php
class SecurityManager {
    public function validateFilename(string $filename): bool {
        // Only allow specific patterns
        $patterns = [
            '/^\d{6}\.pdf$/',                    // MMDDYY.pdf
            '/^Liturgical-\d{6}\.pdf$/',         // Liturgical-MMDDYY.pdf
            '/^\d{2}-[A-Za-z]+-\d{4}\.pdf$/'     // MM-Month-YYYY.pdf
        ];
        
        return array_reduce($patterns, fn($carry, $pattern) => 
            $carry || preg_match($pattern, $filename), false);
    }
    
    public function sanitizeUpload(array $file): array {
        // Validate file type, size, content
        return wp_handle_upload($file, ['test_form' => false]);
    }
}
```

### Cloudflare Rules
```javascript
// Firewall Rule 1: Allow server IP
(ip.src eq YOUR_SERVER_IP and http.request.uri.path contains "/graphql")

// Firewall Rule 2: Block all other GraphQL access  
(http.request.uri.path contains "/graphql")
```

## Error Handling & Logging

### Plugin Logging
```php
class Logger {
    private const LOG_FILE = WP_CONTENT_DIR . '/church-materials.log';
    
    public function logCleanup(array $deletedFiles): void {
        $size = array_sum(array_column($deletedFiles, 'size'));
        $names = array_column($deletedFiles, 'name');
        
        $message = sprintf(
            '[%s] Deleted %d files (%.1fMB): %s',
            date('Y-m-d H:i:s'),
            count($deletedFiles),
            $size / 1024 / 1024,
            implode(', ', $names)
        );
        
        error_log($message . "\n", 3, self::LOG_FILE);
    }
}
```

### Frontend Error Boundaries
```typescript
class PDFErrorBoundary extends Component {
  state = { hasError: false, error: null };
  
  static getDerivedStateFromError(error: Error) {
    return { hasError: true, error };
  }
  
  render() {
    if (this.state.hasError) {
      return (
        <div className="p-8 text-center border rounded-lg">
          <p className="text-destructive mb-2">Error loading PDF</p>
          <Button onClick={() => window.location.reload()}>
            Reload Page
          </Button>
        </div>
      );
    }
    
    return this.props.children;
  }
}
```

---

# Task Document

## Sprint 1: Core Plugin (Week 1-2)

### Day 1-2: Setup & Structure
- [ ] **T001**: Create plugin boilerplate with modern PHP structure
- [ ] **T002**: Set up Composer autoloading and PSR-4 namespace
- [ ] **T003**: Create custom post type `weekly_materials`
- [ ] **T004**: Configure ACF field groups programmatically
- [ ] **T005**: Add WPGraphQL integration for CPT

### Day 3-4: File Processing
- [ ] **T006**: Build `FileProcessor` class with regex patterns
- [ ] **T007**: Implement date extraction from filenames
- [ ] **T008**: Create `MetadataGenerator` with templates
- [ ] **T009**: Add liturgical season calculation
- [ ] **T010**: Hook into WordPress media upload process

### Day 5-7: Cleanup & Admin
- [ ] **T011**: Build `CleanupManager` with WP-Cron integration
- [ ] **T012**: Create admin interface for manual operations
- [ ] **T013**: Add logging system for audit trail
- [ ] **T014**: Implement error handling and validation

## Sprint 2: Frontend Foundation (Week 3)

### Day 8-10: Next.js Setup
- [ ] **T015**: Configure Apollo Client with proper error handling
- [ ] **T016**: Create GraphQL queries and custom hooks
- [ ] **T017**: Set up PDF.js with TypeScript definitions
- [ ] **T018**: Build base `PDFViewer` component with shadcn

### Day 11-14: Components
- [ ] **T019**: Create `CurrentWeekMaterials` page component
- [ ] **T020**: Build `ArchiveList` with pagination
- [ ] **T021**: Add responsive layouts and mobile optimization
- [ ] **T022**: Implement loading states and error boundaries

## Sprint 3: Polish & Security (Week 4)

### Day 15-17: Security Implementation
- [ ] **T023**: Configure Cloudflare firewall rules
- [ ] **T024**: Add rate limiting and IP restrictions
- [ ] **T025**: Implement plugin security validations
- [ ] **T026**: Create security verification scripts

### Day 18-21: Testing & Deployment
- [ ] **T027**: Write unit tests for file processing
- [ ] **T028**: Create integration tests for GraphQL
- [ ] **T029**: Build deployment scripts and documentation
- [ ] **T030**: Performance testing and optimization

## Priority Matrix

### Must Have (P0)
- Filename parsing and metadata generation
- 45-day cleanup functionality
- GraphQL API with current week query
- Basic PDF viewer in Next.js

### Should Have (P1)
- Archive browsing with pagination
- Liturgical season detection
- Mobile-responsive design
- Error handling and logging

### Nice to Have (P2)
- PDF thumbnails
- Advanced search/filtering
- Email notifications for uploads
- Analytics dashboard

## Definition of Done

### Plugin Tasks
- [ ] Code follows PSR-12 standards
- [ ] Unit tests pass with >80% coverage
- [ ] Security scan passes (WPScan)
- [ ] Performance test: <200ms response time
- [ ] Documentation updated

### Frontend Tasks
- [ ] Lighthouse score >90 (Performance, A11y)
- [ ] TypeScript strict mode enabled
- [ ] Mobile responsive (tested on 3 devices)
- [ ] Error states handled gracefully
- [ ] Loading states implemented

## Risk Mitigation

| Risk | Impact | Mitigation |
|------|---------|------------|
| PDF.js performance issues | High | Implement lazy loading, pagination |
| WordPress hosting limitations | Medium | Test on staging, optimize queries |
| Date parsing edge cases | Medium | Comprehensive regex testing |
| GraphQL security concerns | High | IP whitelisting, rate limiting |

## Dependencies

### External
- ACF Pro license
- WPGraphQL plugin
- Cloudflare account with firewall rules
- WordPress 6.0+ with custom post types

### Internal
- Server IP address for Cloudflare
- WordPress admin access
- File upload permissions
- Cron job capabilities
